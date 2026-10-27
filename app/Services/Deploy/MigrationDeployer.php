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
use InvalidArgumentException;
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
final class MigrationDeployer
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
     * @throws InvalidArgumentException If target server no longer exists, or restore has no target path
     * @throws RuntimeException If home directory cannot be resolved or a restored compose file is missing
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
            throw new InvalidArgumentException('target server no longer exists');
        }

        // Resolve deploy root
        $deployRoot = $this->resolveDeployRoot($target);

        // Read restored compose files from manifest
        $composeYaml = $this->readComposeFiles($restore, $target);

        // Build the deployment plan
        $plan = $this->planner->build($restore, $deployRoot, $composeYaml);

        // Process each project in plan order
        foreach ($plan['projects'] as $project) {
            $this->deployProject($restore, $target, $project);
        }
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
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>,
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

        // If this row has a started_at from a previous attempt, run down best-effort first
        if ($deployment->started_at !== null) {
            try {
                $this->launcher->down($target, $project);
            } catch (Throwable) {
                // Down failure never stops the retry
            }
        }

        // Update to RUNNING with started_at
        $deployment->update([
            'status' => DeploymentStatus::RUNNING,
            'phase' => DeploymentPhase::VOLUMES,
            'started_at' => now(),
            'error' => null,
            'log_tail' => null,
        ]);

        try {
            // Phase: VOLUMES - stage the bundle
            $this->launcher->assertNotRunning($target, $project);
            $deployment->update(['phase' => DeploymentPhase::VOLUMES]);
            $this->bundle->stage($target, $project);

            // Phase: IMAGES - pull images (fail-early before any container starts)
            $deployment->update(['phase' => DeploymentPhase::IMAGES]);
            $this->launcher->pull($target, $project);

            // Phase: DUMPS - import databases
            $deployment->update(['phase' => DeploymentPhase::DUMPS]);
            $this->importer->import($target, $project);

            // Phase: START - bring up the stack
            $deployment->update(['phase' => DeploymentPhase::START]);
            $this->launcher->up($target, $project);

            // Success
            $deployment->update([
                'status' => DeploymentStatus::SUCCEEDED,
                'completed_at' => now(),
                'error' => null,
                'log_tail' => null,
            ]);
        } catch (Throwable $e) {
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
}
