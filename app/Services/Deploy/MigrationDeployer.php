<?php

namespace App\Services\Deploy;

use App\Contracts\ServerExecutor;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orchestrates the full deployment of a completed migration restore.
 *
 * For each project in the deployment plan, runs phases in order:
 * VOLUMES (stage bundle) -> IMAGES (pull) -> DUMPS (import databases) -> START (compose up).
 *
 * Deployment rows are the persistent record; one project's failure does not stop others.
 */
class MigrationDeployer
{
    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly DeploymentPlanner $planner,
        private readonly DeployBundleBuilder $bundle,
        private readonly DatabaseImporter $importer,
        private readonly ComposeStackLauncher $launcher,
    ) {}

    /**
     * Deploy a completed restore to the target server.
     *
     * Does not throw; all failures are recorded as Deployment rows.
     */
    public function deploy(Restore $restore): void
    {
        // Guard: deploy flag, completed status, and target server must all be present
        if (! $restore->deploy_after_restore
            || $restore->status !== RestoreStatus::COMPLETED
            || $restore->target_server_id === null) {
            return;
        }

        // Resolve target server
        $target = $restore->targetServer;
        if ($target === null) {
            $this->recordWholeRunFailure($restore, 'target server no longer exists');

            return;
        }

        // Resolve deploy root
        $deployRoot = null;
        try {
            $deployRoot = $this->resolveDeployRoot($target);
        } catch (Throwable $e) {
            $this->recordWholeRunFailure($restore, $e->getMessage());

            return;
        }

        // Read restored compose files from manifest
        $composeYaml = [];
        try {
            $composeYaml = $this->readComposeFiles($restore, $target);
        } catch (Throwable $e) {
            $this->recordWholeRunFailure($restore, $e->getMessage());

            return;
        }

        // Build the deployment plan
        try {
            $plan = $this->planner->build($restore, $deployRoot, $composeYaml);
        } catch (Throwable $e) {
            $this->recordWholeRunFailure($restore, $e->getMessage());

            $error = ResticJsonParser::tailErrorOutput($e->getMessage());
            Log::error('MigrationDeployer caught planner exception', [
                'restore_id' => $restore->id,
                'error' => $error,
            ]);

            return;
        }

        // Process each project in plan order
        foreach ($plan['projects'] as $project) {
            // If project has a planning error, record FAILED and continue
            if (! empty($project['error'])) {
                $this->recordProjectPlanningFailure($restore, $target, $project);

                continue;
            }
            $this->deployProject($restore, $target, $project);
        }
    }

    /**
     * Record a planning failure for a single project.
     *
     * @param  array{
     *     project: string,
     *     working_dir: string,
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{source: string, destination: string}>,
     *     env: array{source: string, destination: string}|null,
     *     services: list<array{name: string, image: string, engine: string|null}>,
     *     binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>,
     *     error: string|null,
     * }  $project
     */
    private function recordProjectPlanningFailure(Restore $restore, Server $target, array $project): void
    {
        $deployment = Deployment::firstOrCreate(
            ['restore_id' => $restore->getKey(), 'project' => $project['project']],
            [
                'status' => DeploymentStatus::PENDING,
                'deploy_path' => $project['deploy_path'],
            ]
        );

        // Skip if already succeeded
        if ($deployment->status === DeploymentStatus::SUCCEEDED) {
            return;
        }

        // Update to FAILED with phase null and redacted error
        $error = ResticJsonParser::tailErrorOutput($project['error']);

        $deployment->update([
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'started_at' => now(),
            'completed_at' => now(),
            'error' => $error,
            'log_tail' => null,
        ]);
    }

    /**
     * Record a failure that cannot be attributed to a specific project.
     */
    public function recordWholeRunFailure(Restore $restore, string $errorMessage): void
    {
        $deployment = Deployment::firstOrCreate(
            ['restore_id' => $restore->getKey(), 'project' => '__deployment__'],
            [
                'status' => DeploymentStatus::PENDING,
                'deploy_path' => null,
            ]
        );

        // Skip if already succeeded
        if ($deployment->status === DeploymentStatus::SUCCEEDED) {
            return;
        }

        // Update to FAILED with phase null and redacted error
        $error = ResticJsonParser::tailErrorOutput($errorMessage);

        $deployment->update([
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'started_at' => now(),
            'completed_at' => now(),
            'error' => $error,
            'log_tail' => null,
        ]);
    }

    /**
     * Resolve the deployment root directory on the target server.
     */
    private function resolveDeployRoot(Server $target): string
    {
        $baseDir = Config::get('deploy.base_dir');
        if ($baseDir !== null && $baseDir !== '') {
            return rtrim($baseDir, '/');
        }

        // Fallback: run printf %s "$HOME" on the target
        $result = $this->executor->execute($target, 'printf %s "$HOME"');
        if ($result->failed()) {
            throw new RuntimeException('cannot resolve the target home directory');
        }

        $home = rtrim($result->stdout, '/');
        if ($home === '') {
            throw new RuntimeException('cannot resolve the target home directory');
        }

        return $home.'/stratum/apps';
    }

    /**
     * Read all restored compose files referenced in the backup manifest.
     *
     * @return array<string, string> Map of absolute restored path => file contents
     *
     * @throws RuntimeException If any restored compose file is missing
     */
    private function readComposeFiles(Restore $restore, Server $target): array
    {
        $targetPath = rtrim($restore->target_path ?? '', '/');
        $manifestComposeFiles = $restore->backup->manifest['compose_files'] ?? [];
        $composeYaml = [];

        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }

            $manifestPaths = $entry['files'] ?? [];
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $restoredPath = $targetPath.'/'.ltrim($manifestPath, '/');

                $result = $this->executor->execute($target, 'cat '.escapeshellarg($restoredPath));
                if ($result->failed()) {
                    throw new RuntimeException("restored compose file missing: {$manifestPath}");
                }

                $composeYaml[$restoredPath] = $result->stdout;
            }
        }

        return $composeYaml;
    }

    /**
     * Deploy a single project through all phases.
     *
     * @param  array{
     *     project: string,
     *     working_dir: string,
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{source: string, destination: string}>,
     *     env: array{source: string, destination: string}|null,
     *     services: list<array{name: string, image: string, engine: string|null}>,
     *     binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string, volume_keys: list<string>}>,
     * }  $project
     */
    private function deployProject(Restore $restore, Server $target, array $project): void
    {
        // firstOrCreate deployment row
        $deployment = Deployment::firstOrCreate(
            ['restore_id' => $restore->getKey(), 'project' => $project['project']],
            [
                'status' => DeploymentStatus::PENDING,
                'deploy_path' => $project['deploy_path'],
            ]
        );

        // Skip already succeeded deployments
        if ($deployment->status === DeploymentStatus::SUCCEEDED) {
            return;
        }

        // If this row has a started_at from a previous attempt that actually started containers,
        // run down best-effort first (before assertNotRunning).
        // We only do this if started_at is set AND the previous phase indicates containers were started
        // (DUMPS or START phase). If phase is VOLUMES or null, the previous attempt failed
        // at or before assertNotRunning, so no containers were started by this deployment.
        $shouldRunDownOnRetry = $deployment->started_at !== null
            && in_array($deployment->phase, [DeploymentPhase::DUMPS, DeploymentPhase::START], true);

        if ($shouldRunDownOnRetry) {
            try {
                $this->launcher->down($target, $project);
            } catch (Throwable) {
                // Down failure never stops the retry
            }

            // Clean up database service volumes to ensure empty target on retry
            // This removes named volumes that persist across 'docker compose down' (without -v)
            $this->cleanupDatabaseVolumes($target, $project);
        }

        // Track whether containers may have been started (so we can clean up on failure)
        $mayHaveStarted = false;

        try {
            // Phase: VOLUMES - stage the bundle
            // Run assertNotRunning BEFORE marking RUNNING/started_at
            // If this fails (foreign stack), started_at remains null and retry won't run down
            $this->launcher->assertNotRunning($target, $project);

            // Now mark as RUNNING with started_at (inside the same try so guard failure leaves started_at null)
            $deployment->update([
                'status' => DeploymentStatus::RUNNING,
                'phase' => DeploymentPhase::VOLUMES,
                'started_at' => now(),
                'error' => null,
                'log_tail' => null,
            ]);

            $this->bundle->stage($target, $project);

            // Phase: IMAGES - pull images (fail-early before any container starts)
            $deployment->update(['phase' => DeploymentPhase::IMAGES]);
            $this->launcher->pull($target, $project);

            // Phase: DUMPS - import databases (starts database containers)
            $deployment->update(['phase' => DeploymentPhase::DUMPS]);
            $mayHaveStarted = true;
            $this->importer->import($target, $project);

            // Phase: START - bring up the stack
            $deployment->update(['phase' => DeploymentPhase::START]);
            $mayHaveStarted = true;
            $this->launcher->up($target, $project);

            // Success
            $deployment->update([
                'status' => DeploymentStatus::SUCCEEDED,
                'completed_at' => now(),
                'error' => null,
                'log_tail' => null,
            ]);
        } catch (Throwable $e) {
            // If containers may have been started, run down best-effort before recording failure
            // Do not run down for VOLUMES-phase failure before any container start,
            // and never run down after assertNotRunning failure (foreign stack)
            if ($mayHaveStarted) {
                try {
                    $this->launcher->down($target, $project);
                } catch (Throwable) {
                    // Down failure (transport exception, etc.) must not mask the primary error
                }
            }

            // If the failure was at assertNotRunning (before started_at was set), ensure started_at is null
            // This is already the case since we only set started_at after assertNotRunning succeeds

            // Failure: record scrubbed error and log tail, then continue with next project
            $error = ResticJsonParser::tailErrorOutput($e->getMessage());
            $logTail = $this->launcher->lastLogTail() ?: null;

            $deployment->update([
                'status' => DeploymentStatus::FAILED,
                'completed_at' => now(),
                'error' => $error,
                'log_tail' => $logTail,
            ]);

            // Do not rethrow; continue with next project
        }
    }

    /**
     * Clean up database service volumes for a project on retry.
     *
     * Removes named volumes that belong to database services in this project's
     * compose stack. Uses the declared volume name from the compose file when
     * present (name: web-app_db_data), otherwise falls back to the compose
     * project format (<slug>_<volume_key>). Skips external volumes entirely.
     * Ensures we don't touch volumes from other compose projects or bind-mounted data.
     *
     * @param  array<string, mixed>  $project  Full project plan from DeploymentPlanner::build()
     *                                         Requires 'slug' and 'databases' with 'volume_keys' and 'volume_declarations'
     */
    private function cleanupDatabaseVolumes(Server $target, array $project): void
    {
        $slug = $project['slug'];
        /** @var list<array{volume_keys: list<string>, volume_declarations: array<string, array{external: bool, name?: string}>}> $databases */
        $databases = $project['databases'];
        $volumeCount = 0;

        foreach ($databases as $db) {
            $volumeKeys = $db['volume_keys'];
            $declarations = $db['volume_declarations'];
            foreach ($volumeKeys as $volumeKey) {
                $declaration = $declarations[$volumeKey] ?? ['external' => false];

                // Skip external volumes - they are managed outside this deployment
                if ($declaration['external'] === true) {
                    Log::debug('Skipping external database volume on retry', [
                        'project' => $project['project'],
                        'volume_key' => $volumeKey,
                    ]);

                    continue;
                }

                // Use declared name if present, otherwise compose project format
                $volumeName = $declaration['name'] ?? $slug.'_'.$volumeKey;
                $volumeCount++;

                $cmd = 'docker volume rm '.escapeshellarg($volumeName);
                $result = $this->executor->execute($target, $cmd);
                // Non-zero exit is swallowed (volume may not exist, or may be in use)
                // We log but don't fail the deployment for volume cleanup issues
                if ($result->failed()) {
                    Log::debug('Failed to remove database volume on retry', [
                        'project' => $project['project'],
                        'volume' => $volumeName,
                        'error' => $result->stderr,
                    ]);
                }
            }
        }

        Log::info('cleanupDatabaseVolumes called', [
            'project' => $project['project'],
            'slug' => $slug,
            'volume_count' => $volumeCount,
        ]);
    }
}
