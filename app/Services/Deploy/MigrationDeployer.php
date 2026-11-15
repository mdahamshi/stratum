<?php

namespace App\Services\Deploy;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Data\Deploy\UnresolvedExcludedMount;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Exceptions\DeploymentExcludedMountsUnresolvedException;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Services\Shared\ComposeInputResolver;
use App\Services\Shared\RootTree;
use App\Support\ShellQuote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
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
        private readonly ComposeInputResolver $composeInputResolver,
    ) {}

    private ?RootTree $rootTree = null;

    /** @var array<string, string> Map of restored compose file path => contents */
    private array $composeYaml = [];

    /**
     * Deploy a completed restore to the target server.
     *
     * Does not throw; all failures are recorded as Deployment rows.
     */
    public function deploy(Restore $restore): void
    {
        // Clean up any non-terminal __deployment__ sentinel from a previous interrupted run
        // Non-terminal means PENDING or RUNNING (in-flight states)
        Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING])
            ->delete();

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

        // Resolve deploy root (needed before excluded-source resolution for auto paths)
        $deployRoot = null;
        try {
            $deployRoot = $this->resolveDeployRoot($target);
        } catch (Throwable $e) {
            $this->recordWholeRunFailure($restore, $e->getMessage());

            return;
        }

        // Check excluded mounts for required deploy_source_path
        $excludedSourcePaths = [];
        try {
            $excludedSourcePaths = $this->resolveExcludedSourcePaths($restore, $target, $deployRoot);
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

        $this->composeYaml = $composeYaml;

        // Build the deployment plan
        try {
            $plan = $this->planner->build($restore, $deployRoot, $composeYaml, $excludedSourcePaths);
        } catch (Throwable $e) {
            $this->recordWholeRunFailure($restore, $e->getMessage());

            $error = ResticJsonParser::tailErrorOutput($e->getMessage());
            Log::error('MigrationDeployer caught planner exception', [
                'restore_id' => $restore->id,
                'error' => $error,
            ]);

            return;
        }

        // Track if any project deployment succeeded (to determine overall success)
        $anyProjectSucceeded = false;

        // Process each project in plan order
        foreach ($plan['projects'] as $project) {
            // If project has a planning error, record FAILED and continue
            if (! empty($project['error'])) {
                $this->recordProjectPlanningFailure($restore, $target, $project);

                continue;
            }
            $this->deployProject($restore, $target, $project);

            // Check if this project succeeded
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', $project['project'])
                ->first();
            if ($deployment && $deployment->status === DeploymentStatus::SUCCEEDED) {
                $anyProjectSucceeded = true;
            }
        }

        // If at least one project succeeded, remove any __deployment__ sentinel row
        // (a successful retry should not leave a stale whole-run failure)
        if ($anyProjectSucceeded) {
            Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->delete();
        } elseif (! empty($plan['projects'])) {
            // No project succeeded: record a whole-run failure only when at least
            // one project actually FAILED. SKIPPED rows are neither failed nor
            // succeeded, so a run with only skipped projects produces no sentinel
            // and no restore error.
            $failedCount = 0;
            $firstFailureMessage = '';
            foreach ($plan['projects'] as $project) {
                $deployment = Deployment::where('restore_id', $restore->getKey())
                    ->where('project', $project['project'])
                    ->first();
                if ($deployment !== null && $deployment->status === DeploymentStatus::FAILED) {
                    $failedCount++;
                    if ($firstFailureMessage === '') {
                        $firstFailureMessage = (string) $deployment->error;
                    }
                }
            }

            if ($failedCount > 0) {
                $totalProjects = count($plan['projects']);
                $summary = "Stack deployment failed for {$failedCount} of {$totalProjects} projects: {$firstFailureMessage}";

                $this->recordWholeRunFailure($restore, $summary);
                $restore->update(['error' => $summary]);
            }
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
        // started_at is NOT set because planning failure happens before any container start
        $error = ResticJsonParser::tailErrorOutput($project['error']);

        $deployment->update([
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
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
        // started_at is NOT set because whole-run failure happens before any project deployment starts
        $error = ResticJsonParser::tailErrorOutput($errorMessage);

        $deployment->update([
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'completed_at' => now(),
            'error' => $error,
            'log_tail' => null,
        ]);
    }

    /**
     * Resolve deploy_source_path for excluded mounts that require a deploy source.
     *
     * Uses DeploySourceRequirement to determine which plan items need a deploy source path.
     * REGENERATABLE and DERIVED items (classification data_nature = REGENERATABLE or
     * DERIVED) are auto-resolved to `<deployRoot>/excluded-sources/<storage_item_id>`,
     * a fresh system-owned empty directory under the deploy root; `deploy_source_path` is
     * ignored even when a stale value is persisted. Persistent and unclassified (null/
     * missing classification) mounts keep the user-path requirement.
     *
     * Resolution follows exists-or-create truth for every required item:
     *   1. An existing path of ANY type (directory, file, socket) on the target
     *      satisfies the requirement with no creation attempted.
     *   2. A missing path is probed on the SOURCE server to determine whether the
     *      mount is a directory, a file, or missing. The probe must answer with exactly
     *      one of 'dir', 'file', or 'missing'; a 'missing' answer follows the directory
     *      branch; an unanswerable probe (failed command or any other stdout) blocks
     *      truthfully with no mkdir attempted. A missing path with a null host_path is
     *      never probed: an auto-resolved item (requiresUserDeploySource() false) takes
     *      the directory branch directly, and a user-path item blocks truthfully with
     *      the 'no source-side path to probe' reason.
     *   3. A file mount blocks truthfully (the source probe reported a file; the path
     *      does not exist on the target — place the file there); auto-creation of a
     *      file bind is never attempted.
     *   4. A directory mount (source answers 'dir' or 'missing') is created with plain
     *      `mkdir -p` over ServerExecutor, falling back to RootTree::prepare()
     *      (boundary prep through a root container) when plain `mkdir -p` fails.
     *   5. The auto path is created like any required path; plain mkdir -p creates the
     *      excluded-sources base implicitly, with RootTree::prepare() as the fallback.
     *
     * Returns an array mapping storage_item_id to the resolved source path.
     *
     * @param  string  $deployRoot  Resolved deploy root on the target server
     * @return array<int, string> storage_item_id => source path
     *
     * @throws DeploymentExcludedMountsUnresolvedException
     */
    private function resolveExcludedSourcePaths(Restore $restore, Server $target, string $deployRoot): array
    {
        $plan = $restore->backup->plan;
        if ($plan === null) {
            return [];
        }

        $manifestComposeFiles = $restore->backup->manifest['compose_files'] ?? [];

        // Get items that require a deploy source
        $requirement = new DeploySourceRequirement;
        $items = $requirement->get($plan, $manifestComposeFiles);

        /** @var list<UnresolvedExcludedMount> $unresolved */
        $unresolved = [];
        $resolved = [];

        foreach ($items as $item) {
            $storageItem = $item->storageItem;
            if ($storageItem === null) {
                continue;
            }

            $application = $storageItem->application;
            $applicationName = $application?->displayName() ?? 'unknown application';
            $mountPath = $storageItem->mount_path;
            $hostPath = $storageItem->host_path;

            // Items that do not require a user deploy source (REGENERATABLE or
            // DERIVED) auto-resolve to a system-owned empty directory under
            // the deploy root; deploy_source_path is ignored even when stale.
            $requiresUserSource = $requirement->requiresUserDeploySource($item);

            if (! $requiresUserSource) {
                $path = $deployRoot.'/excluded-sources/'.$item->storage_item_id;
            } else {
                $deploySourcePath = $item->deploy_source_path;

                if ($deploySourcePath === null || $deploySourcePath === '') {
                    $unresolved[] = new UnresolvedExcludedMount(
                        application: $applicationName,
                        mountPath: $mountPath,
                        hostPath: $hostPath,
                        reason: 'missing source path (deploy_source_path not set)',
                    );

                    continue;
                }

                $path = $deploySourcePath;
            }

            // Resolve the path with exists-or-create truth (task-903):
            // Step 1: an existing path of ANY type (directory, file, socket) resolves.
            $quotedPath = ShellQuote::quote($path);
            $existsResult = $this->executor->execute($target, "test -e {$quotedPath}");
            if ($existsResult->successful()) {
                $resolved[$item->storage_item_id] = $path;

                continue;
            }

            // Null source path handling (task-921):
            //   - auto-resolved item (no user source): no source-side truth to
            //     probe; its auto path is a fresh system-owned directory by
            //     design, so take the directory branch directly.
            //   - user-path item: cannot be classified; block truthfully.
            if ($hostPath === null) {
                if ($requiresUserSource) {
                    $unresolved[] = new UnresolvedExcludedMount(
                        application: $applicationName,
                        mountPath: $mountPath,
                        hostPath: $hostPath,
                        reason: "the excluded mount has no source-side path to probe for {$mountPath} (host_path is null)",
                    );

                    continue;
                }
                // auto: fall through to the directory-creation branch below.
            } else {
                // Step 2: path missing on target — probe the mount's type on the SOURCE server.
                $quotedHostPath = ShellQuote::quote($hostPath);
                $probeResult = $this->executor->execute(
                    $restore->backup->server,
                    "if test -d {$quotedHostPath}; then echo dir; elif test -e {$quotedHostPath}; then echo file; else echo missing; fi"
                );
                $sourceType = trim($probeResult->stdout);

                // Gate the probe: accept only the observed vocabulary. A failed probe or
                // any stdout outside {dir, file, missing} is unanswerable and must block
                // truthfully — never silently fall through to the directory branch.
                if ($probeResult->failed() || ! in_array($sourceType, ['dir', 'file', 'missing'], true)) {
                    $observed = $sourceType;
                    if ($observed === '') {
                        $observed = (string) $probeResult->exitCode;
                    }
                    $unresolved[] = new UnresolvedExcludedMount(
                        application: $applicationName,
                        mountPath: $mountPath,
                        hostPath: $hostPath,
                        reason: "cannot determine the excluded mount type for {$hostPath} (source probe returned: {$observed})",
                    );

                    continue;
                }

                // Step 4: file mount (source answers 'file') blocks truthfully.
                if ($sourceType === 'file') {
                    $unresolved[] = new UnresolvedExcludedMount(
                        application: $applicationName,
                        mountPath: $mountPath,
                        hostPath: $hostPath,
                        reason: "the source probe reported a file for {$hostPath}; the path does not exist on the target — place the file there",
                    );

                    continue;
                }

                // directory mount (dir/missing) falls through to creation
            }

            // Step 3: directory mount (source answers 'dir' or 'missing') — create.
            $mkdirResult = $this->executor->execute($target, "mkdir -p {$quotedPath}");
            if ($mkdirResult->successful()) {
                $resolved[$item->storage_item_id] = $path;

                continue;
            }

            // Plain mkdir denied — try sanctioned root-container boundary prep.
            $this->rootTree ??= new RootTree($this->executor);
            if ($this->rootTree->prepare($target, $path)) {
                $resolved[$item->storage_item_id] = $path;

                continue;
            }

            $unresolved[] = new UnresolvedExcludedMount(
                application: $applicationName,
                mountPath: $mountPath,
                hostPath: $hostPath,
                reason: $this->boundaryFallbackFailureReason($path, $mkdirResult),
            );
        }

        if ($unresolved !== []) {
            /** @var Collection<int, UnresolvedExcludedMount> $unresolvedCollection */
            $unresolvedCollection = collect($unresolved);
            throw new DeploymentExcludedMountsUnresolvedException($unresolvedCollection);
        }

        return $resolved;
    }

    /**
     * Compose the unresolved reason for a directory mount whose plain `mkdir -p`
     * failed and whose root-container boundary prep also failed.
     *
     * Asserts only observed facts: the mkdir failure detail (its stderr, or its
     * exit code when stderr is empty) and that boundary prep failed. It never
     * asserts a cause (e.g. permission denied) the code did not observe.
     */
    private function boundaryFallbackFailureReason(string $path, CommandResult $mkdirResult): string
    {
        $detail = trim($mkdirResult->stderr);

        if ($detail === '') {
            $detail = "exit code {$mkdirResult->exitCode}";
        }

        return "cannot create {$path}: mkdir failed ({$detail}); boundary prep (root container) also failed";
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
        $targetPath = $restore->target_path ?? '';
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
                $restoredPath = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);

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
     *     binds?: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string, volume_keys: list<string>}>,
     * }  $project
     */
    private function deployProject(Restore $restore, Server $target, array $project): void
    {
        // Determine if this deployment binds the restore tree:
        // true when any bind has move=false (data directory bind, data stays in the tree)
        // false when every bind has move=true (all data moved out of the tree)
        // A project with databases[] also binds the tree: DeployBundleBuilder mounts
        // dirname($db['dump_source']) (a path inside the restore tree) read-only into
        // each database service, and that override is applied to every compose invocation
        // including the final START, so the tree stays referenced for the stack's lifetime.
        // missing binds ⇒ conservative true; an empty binds array ⇒ false — nothing stays in the tree
        $bindsRestoreTree = ! array_key_exists('binds', $project);
        if (is_array($project['binds'] ?? null)) {
            foreach ($project['binds'] as $bind) {
                if ($bind['move'] === false) {
                    $bindsRestoreTree = true;
                    break;
                }
            }
        }

        // Downstream stages (DeployBundleBuilder) require the binds key to exist; a
        // planner that omits it is treated as having no binds for staging purposes
        // (the conservative flag above already keeps the tree).
        if (! is_array($project['binds'] ?? null)) {
            $project['binds'] = [];
        }

        // Database-bearing projects bind the restore tree via the dump mount.
        if (! empty($project['databases'])) {
            $bindsRestoreTree = true;
        }

        // firstOrCreate deployment row
        $deployment = Deployment::firstOrCreate(
            ['restore_id' => $restore->getKey(), 'project' => $project['project']],
            [
                'status' => DeploymentStatus::PENDING,
                'deploy_path' => $project['deploy_path'],
                'binds_restore_tree' => $bindsRestoreTree,
            ]
        );

        // If the row was NOT freshly created (pre-existing, e.g., from a planning failure)
        // and its status is not SUCCEEDED, update binds_restore_tree to the computed value.
        // This fixes the retry path where recordProjectPlanningFailure created the row
        // without the flag, and firstOrCreate only applies attributes on create.
        if (! $deployment->wasRecentlyCreated && $deployment->status !== DeploymentStatus::SUCCEEDED) {
            $deployment->update(['binds_restore_tree' => $bindsRestoreTree]);
        }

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

                // Clean up database service volumes to ensure empty target on retry
                // This removes ONLY volumes owned by this deployment (<slug>_<key> for non-explicit, non-external)
                $this->cleanupDatabaseVolumes($target, $project, $deployment);

                // Refresh deployment to get any non-retryable error set by cleanupDatabaseVolumes
                $deployment->refresh();
            } catch (Throwable $e) {
                // Retry teardown failure (down or cleanupDatabaseVolumes) must not escape deployProject().
                // Mark this project FAILED with redacted error, preserve phase/started_at/non-retryable marker,
                // and continue with the next project.
                $preservedError = (str_contains($deployment->error ?? '', 'not retryable')) ? $deployment->error : null;
                $freshError = ResticJsonParser::tailErrorOutput($e->getMessage());
                $error = $preservedError !== null ? $preservedError.'; '.$freshError : $freshError;

                $deployment->update([
                    'status' => DeploymentStatus::FAILED,
                    'completed_at' => now(),
                    'error' => $error,
                    // Preserve phase and started_at from the retry state
                    'log_tail' => null,
                ]);

                // Do not proceed with this project's deployment; continue with next project
                return;
            }
        }

        // Track whether containers may have been started (so we can clean up on failure)
        $mayHaveStarted = false;

        try {
            // Phase: VOLUMES - stage the bundle first, so assertNotRunning runs
            // against the staged compose/.env/override files.
            $this->bundle->stage($target, $project);

            // Run assertNotRunning AFTER staging. If this fails (foreign stack),
            // started_at remains null and retry won't run down.
            $this->launcher->assertNotRunning($target, $project);

            // Probe target for containers whose names match the staged compose
            // file's container_name entries. A project whose stack already runs
            // is SKIPPED rather than failed (no pull/import/up/down/cleanup).
            $runningNames = [];
            $psResult = $this->executor->execute($target, "docker ps --format '{{.Names}}'");
            if ($psResult->successful()) {
                foreach (explode("\n", (string) $psResult->stdout) as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $runningNames[] = $line;
                    }
                }
            }

            $stagedNames = $this->stagedContainerNames($project);
            $matching = array_values(array_intersect($runningNames, $stagedNames));

            if ($matching !== []) {
                $deployment->update([
                    'status' => DeploymentStatus::SKIPPED,
                    'phase' => null,
                    'completed_at' => now(),
                    'error' => 'Already running: '.implode(', ', $matching),
                    'log_tail' => null,
                ]);

                return;
            }

            // Now mark as RUNNING with started_at (inside the same try so guard failure leaves started_at null)
            // Preserve non-retryable error if present (contains "not retryable")
            $preservedError = (str_contains($deployment->error ?? '', 'not retryable')) ? $deployment->error : null;
            $deployment->update([
                'status' => DeploymentStatus::RUNNING,
                'phase' => DeploymentPhase::VOLUMES,
                'started_at' => now(),
                'error' => $preservedError,
                'log_tail' => null,
            ]);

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

            // Success - preserve non-retryable error if present
            $preservedError = (str_contains($deployment->error ?? '', 'not retryable')) ? $deployment->error : null;
            $deployment->update([
                'status' => DeploymentStatus::SUCCEEDED,
                'completed_at' => now(),
                'error' => $preservedError,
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
            // Preserve any "not retryable" error marker from cleanupDatabaseVolumes
            $preservedError = (str_contains($deployment->error ?? '', 'not retryable')) ? $deployment->error : null;
            $freshError = ResticJsonParser::tailErrorOutput($e->getMessage());
            // If we have a preserved non-retryable marker, append the fresh error to it
            $error = $preservedError !== null ? $preservedError.'; '.$freshError : $freshError;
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
     * Extract the container_name entries declared in the project's staged compose
     * files (parsed Laravel-side from the staged compose text).
     *
     * @param  array<string, mixed>  $project
     * @return list<string>
     */
    private function stagedContainerNames(array $project): array
    {
        $names = [];

        foreach ($project['files'] ?? [] as $file) {
            if (! is_array($file)) {
                continue;
            }
            $source = $file['source'] ?? null;
            if (! is_string($source)) {
                continue;
            }

            $yaml = $this->composeYaml[$source] ?? null;
            if (! is_string($yaml) || $yaml === '') {
                continue;
            }

            try {
                $parsed = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
            } catch (Throwable) {
                continue;
            }

            if (! is_array($parsed) || ! isset($parsed['services']) || ! is_array($parsed['services'])) {
                continue;
            }

            foreach ($parsed['services'] as $service) {
                if (! is_array($service)) {
                    continue;
                }
                $containerName = $service['container_name'] ?? null;
                if (is_string($containerName) && $containerName !== '') {
                    $names[] = $containerName;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Clean up database service volumes for a project on retry.
     *
     * Removes ONLY volumes owned by this deployment: the <slug>_<key> form for
     * declarations with NO explicit name: and NOT external: true.
     * Skips explicit-name and external volumes entirely, recording a non-retryable
     * error on the deployment row so the UI can suppress the retry button.
     *
     * @param  array<string, mixed>  $project  Full project plan from DeploymentPlanner::build()
     *                                         Requires 'slug' and 'databases' with 'volume_keys' and 'volume_declarations'
     */
    private function cleanupDatabaseVolumes(Server $target, array $project, Deployment $deployment): void
    {
        $slug = $project['slug'];
        /** @var list<array{volume_keys: list<string>, volume_declarations: array<string, array{external: bool, name?: string}>}> $databases */
        $databases = $project['databases'];
        $volumeCount = 0;
        $nonRetryableErrors = [];

        foreach ($databases as $db) {
            $volumeKeys = $db['volume_keys'];
            $declarations = $db['volume_declarations'];
            foreach ($volumeKeys as $volumeKey) {
                $declaration = $declarations[$volumeKey] ?? ['external' => false];

                // Skip external volumes - they are managed outside this deployment
                if ($declaration['external'] === true) {
                    $volumeName = $declaration['name'] ?? $slug.'_'.$volumeKey;
                    $nonRetryableErrors[] = "database volume {$volumeName} is external; deployment is not retryable";
                    Log::debug('Skipping external database volume on retry (non-retryable)', [
                        'project' => $project['project'],
                        'volume_key' => $volumeKey,
                        'volume_name' => $volumeName,
                    ]);

                    continue;
                }

                // Skip explicit-name volumes - they are not restore-scoped (shared across deployments)
                if (isset($declaration['name']) && $declaration['name'] !== '') {
                    $volumeName = $declaration['name'];
                    $nonRetryableErrors[] = "database volume {$volumeName} is not restore-scoped; deployment is not retryable";
                    Log::debug('Skipping explicit-name database volume on retry (non-retryable)', [
                        'project' => $project['project'],
                        'volume_key' => $volumeKey,
                        'volume_name' => $volumeName,
                    ]);

                    continue;
                }

                // This deployment owns the volume: use <slug>_<key> format
                $volumeName = $slug.'_'.$volumeKey;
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

        // Record non-retryable error on deployment if any volumes were skipped
        if ($nonRetryableErrors !== []) {
            $error = implode('; ', $nonRetryableErrors);
            $deployment->update(['error' => $error]);
        }

        Log::info('cleanupDatabaseVolumes called', [
            'project' => $project['project'],
            'slug' => $slug,
            'volume_count' => $volumeCount,
            'non_retryable_errors' => $nonRetryableErrors,
        ]);
    }
}
