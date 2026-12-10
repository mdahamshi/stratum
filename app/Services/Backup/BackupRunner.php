<?php

namespace App\Services\Backup;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\DestinationCheckStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Notifications\BackupCompletedWithSkipsNotification;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Restore\CanceledRestoreException;
use App\Services\Shared\ImageDigestResolver;
use App\Services\Shared\RootTree;
use App\Services\StorageDiscovery\ContainerMountParser;
use App\Support\StratumOwnedContainer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates the full backup run: guard → row → plan check → dumps → restic → manifest.
 *
 * Services-over-fat-models; constructor-injects ServerExecutor.
 * Exception-safe: any throwable marks the backup row FAILED.
 *
 * Auditing: the SUCCESS and FAILURE audit rows are written beside the status
 * writes that produce them. That is one row per status write, not one row per
 * run: the success path keeps going inside the same try (the skipped-dump
 * notification), so a throwable there lands in the catch and records a second
 * FAILURE row for the same backup while the backup row flips COMPLETED to
 * FAILED. Both rows carry the same backup id, so the trail reads as the
 * sequence it was. Rows the orphan sweep marks FAILED (older RUNNING or
 * QUEUED backups — see StaleInFlightBackupReaper) are NOT audited: that sweep
 * is a maintenance pass over other runs, not this run's outcome.
 *
 * Alerting: the FAILURE status write also emits a BACKUP_FAILED execution
 * alert (ExecutionAlerts, dedup-keyed per backup row) carrying the same
 * scrubbed tail — operator-facing, beside the audit row. The COMPLETED path
 * emits nothing.
 */
class BackupRunner
{
    protected ImageDigestResolver $imageDigestResolver;

    /**
     * When set (e.g. by RunMigrationJob for a fresh-mode migration), the
     * backup's poll loop also watches this Restore row and aborts with
     * CanceledRestoreException once it leaves QUEUED.
     */
    public ?int $restoreId = null;

    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected DatabaseDumpEngine $dumpEngine,
        protected ComposeStagingEngine $composeStagingEngine,
        protected ResticWrapper $resticWrapper,
        protected AuditLogger $audit,
        // Nullable-by-default so the hand-built runners in the test suite keep
        // constructing with five arguments; production resolves it from the
        // container on first use (see reaper()).
        protected ?StaleInFlightBackupReaper $reaper = null,
        protected ExecutionAlerts $alerts = new ExecutionAlerts,
        protected ?BackupRepositoryProvisioner $provisioner = null,
        protected ?RootTree $rootTree = null,
        ?ImageDigestResolver $imageDigestResolver = null,
    ) {
        $this->rootTree ??= new RootTree($this->executor);
        $this->imageDigestResolver = $imageDigestResolver ?? new ImageDigestResolver($this->executor);
    }

    /**
     * Run a backup for the given server, destination, and plan.
     *
     * When `$queuedBackup` is given (the dispatch site created the row QUEUED
     * before dispatching, GF-25c) the run ADOPTS that row — flipping it to
     * RUNNING — instead of creating a second one. Without it the row is created
     * here, RUNNING, as the scheduled path still does.
     *
     * @throws \InvalidArgumentException If plan is not finalized, or the handed-off row
     *                                   is not a matching QUEUED row
     * @throws \LogicException If a QUEUED or RUNNING backup already exists for
     *                         (server_id, repository_id) other than the handed-off row,
     *                         or an included path is a path-boundary descendant of another
     */
    public function run(
        Server $server,
        BackupDestination $destination,
        BackupPlan $plan,
        ?Backup $queuedBackup = null,
        ?int $restoreId = null,
    ): Backup {
        if ($restoreId !== null) {
            $this->restoreId = $restoreId;
        }

        // Resolve the repository row for this (server, destination) pair
        // before the reaper/guard so the run uses the server's own repo.
        $repository = $this->provisioner()->forServerAndDestination($server, $destination);

        // When a restore id is in play (fresh-mode migration), wrap the
        // executor and engines so the backup's poll loop can observe a
        // canceled Restore row and abort mid-run.
        $originalExecutor = $this->executor;
        $originalResticWrapper = $this->resticWrapper;
        $originalDumpEngine = $this->dumpEngine;
        $wrapped = $this->restoreId !== null;

        if ($wrapped) {
            $proxy = new class($this->executor, $this) implements ServerExecutor
            {
                public function __construct(
                    private ServerExecutor $inner,
                    private BackupRunner $runner,
                ) {}

                public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
                {
                    if ($this->runner->restoreId !== null) {
                        $restore = Restore::find($this->runner->restoreId);
                        if ($restore !== null) {
                            if ($restore->status !== RestoreStatus::QUEUED) {
                                throw new CanceledRestoreException("Restore #{$this->runner->restoreId} was canceled");
                            }

                            // Heartbeat the pre-created QUEUED restore row so the
                            // reaper's liveness arm (updated_at) sees a live
                            // migration during a long backup phase.
                            $restore->touch();
                        }
                    }

                    return $this->inner->execute($server, $command, $timeoutSeconds);
                }

                public function disconnect(Server $server): void
                {
                    $this->inner->disconnect($server);
                }
            };

            $this->executor = $proxy;
            $this->resticWrapper = new ResticWrapper($proxy);
            $this->dumpEngine = new DatabaseDumpEngine($proxy);
        }

        try {
            // D7: Plan must be finalized
            if ($plan->finalized_at === null || $plan->blocked_reason !== null) {
                throw new \InvalidArgumentException(
                    "Backup plan {$plan->id} is not finalized: ".($plan->blocked_reason ?? 'no finalized_at')
                );
            }

            // D6: The orphan sweep (RUNNING rows whose heartbeat went stale past
            // the reap threshold, and QUEUED rows whose job was lost) runs
            // BEFORE the guard: a stranded row would otherwise refuse the very
            // run that could clear it. This run keeps its own row's heartbeat
            // fresh through every poll loop below (P1-7).
            // Extracted verbatim from this method — see StaleInFlightBackupReaper.
            $this->reaper()->reap($server, $repository);

            // D6: One-in-flight guard. A QUEUED row blocks a second dispatch just
            // like a RUNNING one does — the run it represents is still outstanding.
            // The row handed to this run is exempt: this IS that run.
            $inFlightQuery = Backup::where('server_id', $server->getKey())
                ->where('repository_id', $repository->getKey())
                ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING]);

            if ($queuedBackup !== null) {
                $inFlightQuery->whereKeyNot($queuedBackup->getKey());
            }

            if ($inFlightQuery->exists()) {
                throw new \LogicException(
                    "A QUEUED or RUNNING backup already exists for server {$server->getKey()} and repository {$repository->getKey()}"
                );
            }

            $backup = $queuedBackup !== null
                ? $this->adoptQueuedBackup($queuedBackup, $server, $destination, $plan, $repository)
                : $this->createBackupRow($server, $destination, $plan, $repository);

            $stagingDir = $this->buildStagingDir($server->getKey(), $backup->getKey());
            $composeStagingDir = $this->buildComposeStagingDir($server->getKey(), $backup->getKey());

            // Get included paths from plan items (includes path-boundary guard)
            $includedPaths = $this->getIncludedPaths($plan);

            // REQUIRED included items whose storage item has no measured host path
            // are never handed to restic: record them as explicit skips instead of
            // dropping them silently (audit P2-1).
            $skippedIncludedItems = $this->getSkippedIncludedItems($plan);

            // Pre-create the per-backup run directory (the parent of both the dumps and
            // compose staging trees) as the SSH user. Docker creates nonexistent
            // bind-mount sources as root, which left the staging tree root-owned and
            // broke the non-root compose mkdir and the cleanup (user-reported 2026-10-24).
            // Preparing the run dir (not the `dumps` leaf) means both the `dumps` and
            // `compose` children are created by the SSH user under a user-owned parent.
            // Routed through RootTree so the boundary directory is prepared (mkdir -p +
            // non-recursive chown) via a root container — never chown recursively.
            // The guard above fires first: no host container launches before the plan
            // boundary check.
            // The prepare result is checked: a failure here is otherwise invisible
            // until the compose mkdir fails deep in the run, leaving a silently-broken
            // staging manifest (run-117). Failing here follows the same safe-by-default
            // philosophy as D4's all-dumps-failed mapping; nothing launches before this
            // guard.
            if (! $this->rootTree->prepare($server, dirname($stagingDir))) {
                throw new \RuntimeException(sprintf(
                    'Failed to prepare the staging boundary %s on the target host (root-container mkdir -p + chown failed); refusing to run a backup whose dumps and compose staging could be silently broken. Fix the host\'s staging tree ownership (sudo rm -rf %s or sudo chown -R %s %s) and retry.',
                    dirname($stagingDir),
                    config('backup.staging_dir'),
                    $server->ssh_user,
                    config('backup.staging_dir'),
                ));
            }

            // Capture image references and refresh runtime envs (best-effort, never throws)
            $captureResult = $this->refreshCapturedRuntimeEnvs($server);

            // Detect database containers
            $databases = $this->detectDatabases($server);

            // Load all applications for this server once. Keep every row (do not
            // collapse by container_name): archived names must reflect ALL
            // archived rows, and the exclusion lookup keeps ALL applications
            // per container_name so that ANY excluded match excludes the database.
            $applications = Application::where('server_id', $server->getKey())
                ->whereNotNull('container_name')
                ->get();

            // Exclude databases belonging to archived applications: union of
            // every archived row's container_name.
            $archivedContainerNames = array_values(array_unique(array_filter(
                array_map(fn (Application $app): ?string => $app->archived_at ? $app->container_name : null, $applications->all())
            )));

            // Exclusion lookup: all applications per container_name.
            $applicationsByContainerName = [];
            foreach ($applications as $application) {
                $applicationsByContainerName[$application->container_name][] = $application;
            }

            if (! empty($archivedContainerNames)) {
                $databases = array_filter($databases, function (array $db) use ($archivedContainerNames) {
                    return ! in_array($db['container_name'], $archivedContainerNames, true);
                });
                $databases = array_values($databases);
            }

            // Exclude databases belonging to applications with backup exclusions
            $exclusionResolver = new BackupExclusionResolver;
            $exclusionSet = $exclusionResolver->forServer($server);
            $databases = array_filter($databases, function (array $db) use ($applicationsByContainerName, $exclusionSet) {
                $apps = $applicationsByContainerName[$db['container_name']] ?? [];

                return empty($apps) || ! array_reduce($apps, fn (bool $carry, Application $app): bool => $carry || $exclusionSet->excludes($app), false);
            });
            $databases = array_values($databases);

            // Run database dumps
            $backup->update(['phase' => BackupPhase::DUMPING_DATABASES]);
            $dbDumpResults = $this->dumpEngine->runDumps($server, $backup->getKey(), $stagingDir, $databases);

            // Check if all DB dumps failed/skipped
            $allFailedOrSkipped = ! empty($dbDumpResults) &&
                collect($dbDumpResults)->every(fn ($r) => in_array($r['status'], ['failed', 'skipped']));

            if ($allFailedOrSkipped) {
                throw new \RuntimeException('All detected database dumps failed or were skipped');
            }

            // Stage compose project files
            $backup->update(['phase' => BackupPhase::STAGING_COMPOSE]);
            $imageReferences = BackupImageReferences::fromEntries($captureResult['containers']);
            $composeFileResults = $this->composeStagingEngine->runStaging($server, $backup->getKey(), $composeStagingDir, $imageReferences);

            // Initialize restic repository
            $repoConfig = $this->resticRepository->build($repository);
            $backup->update(['phase' => BackupPhase::BACKING_UP]);

            try {
                $this->resticWrapper->initIfNeeded($server, $repoConfig['env'], $backup->getKey());

                $repository->recordCheck(DestinationCheckStatus::INITIALIZED);
            } catch (\Throwable $e) {
                $repository->recordCheck(DestinationCheckStatus::FAILED);

                throw $e;
            }

            // Prepare paths for restic: included host paths + staging dump dir + compose staging dir
            $resticPaths = array_merge($includedPaths, [$stagingDir, $composeStagingDir]);

            // Run restic backup
            $containerName = "stratum-restic-{$server->getKey()}-{$backup->getKey()}";
            $resticResult = $this->resticWrapper->backup($server, $containerName, $repoConfig['env'], $resticPaths, $backup->getKey(), $this->getExcludes($plan));
            $backup->update(['phase' => BackupPhase::FINALIZING]);

            // Get snapshot paths for verification
            $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $resticResult['snapshot_id'], $repoConfig['env'], $backup->getKey());

            // Capture snapshot footprint (stored bytes) via restic stats --mode raw-data
            $storedBytes = $this->resticWrapper->snapshotFootprint($server, $resticResult['snapshot_id'], $repoConfig['env']);

            // Build manifest
            $manifest = [
                'db_dumps' => $dbDumpResults,
                'compose_files' => $composeFileResults,
                'skipped_items' => $skippedIncludedItems,
                'snapshot' => [
                    'snapshot_id' => $resticResult['snapshot_id'],
                    'files_new' => $resticResult['files_new'],
                    'bytes_added' => $resticResult['bytes_added'],
                    'total_files' => $resticResult['total_files'],
                    'total_bytes' => $resticResult['total_bytes'],
                    'stored_bytes' => $storedBytes,
                ],
                'snapshot_paths' => $snapshotPaths,
                'images' => $captureResult['containers'],
                'images_capture' => [
                    'status' => $captureResult['status'],
                    'reason' => $captureResult['reason'],
                ],
            ];

            // Update backup to COMPLETED
            $backup->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => $resticResult['snapshot_id'],
                'completed_at' => now(),
                'manifest' => $manifest,
            ]);

            // Audit the outcome next to the status write that produced it.
            $this->audit->record(
                AuditAction::BACKUP_RUN,
                AuditResult::SUCCESS,
                Backup::class,
                $backup->getKey(),
                "Backup #{$backup->getKey()} for {$server->name}",
                [
                    'server_id' => $server->getKey(),
                    'plan_id' => $plan->getKey(),
                    'repository_id' => $repository->getKey(),
                ],
                $server->user_id,
            );

            // Send notification if any database dumps were skipped. This is
            // post-COMPLETED, status-non-determining work: a mailer (or any
            // other) failure here must never rewrite the COMPLETED row to
            // FAILED, nor fire the failure audit/alert. Log and swallow.
            $skippedDumps = collect($manifest['db_dumps'])
                ->filter(fn ($dump) => $dump['status'] === 'skipped')
                ->all();

            if (! empty($skippedDumps)) {
                $user = $backup->server->user;
                if ($user) {
                    try {
                        $user->notify((new BackupCompletedWithSkipsNotification($backup))->afterCommit());
                    } catch (\Throwable $e) {
                        Log::warning("Failed to send skipped-dump notification for backup #{$backup->getKey()}", [
                            'backup_id' => $backup->getKey(),
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            return $backup->fresh();

        } catch (\Throwable $e) {
            // D6: Exception safety - mark FAILED, unless the row was canceled by
            // the operator mid-run: a canceled run must stay CANCELED.
            if (isset($backup)) {
                $freshBackup = $backup->fresh();
                if ($freshBackup !== null && $freshBackup->status === BackupStatus::CANCELED) {
                    throw $e;
                }
                $errorManifest = $backup->manifest ?? [];
                // Include db_dumps results in the error manifest so the operator
                // can see which dumps succeeded/failed even when the overall run fails.
                if (isset($dbDumpResults)) {
                    $errorManifest['db_dumps'] = $dbDumpResults;
                }
                // Include compose_files results in the error manifest for the same reason.
                if (isset($composeFileResults)) {
                    $errorManifest['compose_files'] = $composeFileResults;
                }
                // Include skipped host-path items in the error manifest for the same reason.
                if (isset($skippedIncludedItems)) {
                    $errorManifest['skipped_items'] = $skippedIncludedItems;
                }
                // Same scrubbed tail the FAILED row stores, so the audit row
                // and the backup row can never disagree about what went wrong.
                $error = ResticJsonParser::tailErrorOutput($e->getMessage());
                $errorManifest['error'] = $error;

                $backup->update([
                    'status' => BackupStatus::FAILED,
                    'completed_at' => now(),
                    'manifest' => $errorManifest,
                ]);

                $this->audit->record(
                    AuditAction::BACKUP_RUN,
                    AuditResult::FAILURE,
                    Backup::class,
                    $backup->getKey(),
                    "Backup #{$backup->getKey()} for {$server->name}",
                    [
                        'server_id' => $server->getKey(),
                        'plan_id' => $plan->getKey(),
                        'repository_id' => $repository->getKey(),
                        'error' => $error,
                    ],
                    $server->user_id,
                );

                // Same scrubbed tail, alert-formatted: the FAILED audit row and
                // the operator-facing alert can never disagree about the error.
                $this->alerts->failure(AlertType::BACKUP_FAILED, $backup, 'Backup failed', [
                    'error' => $error,
                    'plan_id' => $plan->getKey(),
                    'repository_id' => $repository->getKey(),
                ]);
            }

            throw $e;
        } finally {
            // Restore wrapped executor/engines if they were swapped for a
            // cancel-aware run.
            if ($wrapped) {
                $this->executor = $originalExecutor;
                $this->resticWrapper = $originalResticWrapper;
                $this->dumpEngine = $originalDumpEngine;
            }

            // Release the executor connection for this server
            $this->executor->disconnect($server);
            // Best-effort cleanup of staging dirs
            if (isset($stagingDir)) {
                $this->cleanupStagingDir($server, $stagingDir);
            }
            if (isset($composeStagingDir)) {
                $this->cleanupStagingDir($server, $composeStagingDir);
            }
        }
    }

    /**
     * Run restic forget --prune on the destination's repository.
     *
     * @return list<string> Pruned snapshot IDs
     *
     * @throws \RuntimeException If forget fails or times out
     */
    public function forget(
        Server $server,
        BackupDestination $destination,
        int $keepDaily,
        int $keepWeekly,
        int $keepMonthly,
        BackupRepository $repository,
    ): array {
        $repoConfig = $this->resticRepository->build($repository);

        return $this->resticWrapper->forget(
            $server,
            $repoConfig['env'],
            $keepDaily,
            $keepWeekly,
            $keepMonthly,
            null,
        );
    }

    /**
     * The orphan reaper, resolved once. The constructor parameter is optional so
     * the test suite's hand-built runners keep their five-argument shape; the
     * container supplies it in production.
     */
    private function reaper(): StaleInFlightBackupReaper
    {
        return $this->reaper ??= app(StaleInFlightBackupReaper::class);
    }

    private function provisioner(): BackupRepositoryProvisioner
    {
        return $this->provisioner ??= app(BackupRepositoryProvisioner::class);
    }

    /**
     * Adopt a row the dispatch site created QUEUED: flip it to RUNNING and stamp
     * started_at. Fails closed on a row that isn't actually a QUEUED row for this
     * (server, destination, plan) — adopting a RUNNING/FAILED/foreign row would
     * attribute a run's manifest and container names to the wrong backup.
     *
     * @throws \InvalidArgumentException
     */
    private function adoptQueuedBackup(
        Backup $queuedBackup,
        Server $server,
        BackupDestination $destination,
        BackupPlan $plan,
        BackupRepository $repository,
    ): Backup {
        if ($queuedBackup->status !== BackupStatus::QUEUED) {
            throw new \InvalidArgumentException(
                "Backup row {$queuedBackup->getKey()} is not QUEUED (status: {$queuedBackup->status->value}) — refusing to adopt it"
            );
        }

        if ($queuedBackup->server_id !== $server->getKey()
            || $queuedBackup->repository_id !== $repository->getKey()
            || $queuedBackup->plan_id !== $plan->getKey()) {
            throw new \InvalidArgumentException(
                "Backup row {$queuedBackup->getKey()} does not belong to server {$server->getKey()}, repository {$repository->getKey()}, plan {$plan->getKey()} — refusing to adopt it"
            );
        }

        $queuedBackup->update([
            'status' => BackupStatus::RUNNING,
            'started_at' => now(),
        ]);

        return $queuedBackup;
    }

    /**
     * Create a new RUNNING backup row, catching unique violations from the
     * partial unique index on (server_id, repository_id) where status in
     * ('queued','running'). If a concurrent request already created the row,
     * throw the same LogicException the application-level guard throws.
     *
     * @throws \LogicException
     */
    private function createBackupRow(
        Server $server,
        BackupDestination $destination,
        BackupPlan $plan,
        BackupRepository $repository,
    ): Backup {
        try {
            return Backup::create([
                'server_id' => $server->getKey(),
                'plan_id' => $plan->getKey(),
                'repository_id' => $repository->getKey(),
                'status' => BackupStatus::RUNNING,
                'started_at' => now(),
                'manifest' => [
                    'db_dumps' => [],
                    'snapshot' => null,
                ],
            ]);
        } catch (UniqueConstraintViolationException $e) {
            throw new \LogicException(
                "A QUEUED or RUNNING backup already exists for server {$server->getKey()} and repository {$repository->getKey()}"
            );
        }
    }

    /**
     * Get included host paths from the plan.
     *
     * @return list<string>
     *
     * @throws \LogicException If any included path is a path-boundary descendant of another
     */
    private function getIncludedPaths(BackupPlan $plan): array
    {
        /** @var list<string> $paths */
        $paths = $plan->items()
            ->where('included', true)
            ->orderBy('id')
            ->with('storageItem')
            ->get()
            ->map(fn ($item) => $item->storageItem?->host_path)
            ->filter(fn ($path): bool => $path !== null)
            ->values()
            ->all();

        for ($i = 0; $i < count($paths); $i++) {
            for ($j = 0; $j < count($paths); $j++) {
                if ($i === $j) {
                    continue;
                }
                $a = $paths[$i];
                $b = $paths[$j];
                if ($a === $b || str_starts_with($b, $a.'/')) {
                    throw new \LogicException(
                        "Included path {$b} is a path-boundary descendant of included path {$a}"
                    );
                }
            }
        }

        return $paths;
    }

    /**
     * Collect REQUIRED included plan items whose storage item has no measured
     * host path. These are never handed to restic; they are recorded as explicit
     * skips so the run's coverage reporting stays honest (audit P2-1).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getSkippedIncludedItems(BackupPlan $plan): array
    {
        return $plan->items()
            ->where('included', true)
            ->orderBy('id')
            ->with('storageItem')
            ->get()
            ->filter(fn ($item): bool => $item->policy === Policy::REQUIRED && blank($item->storageItem?->host_path))
            ->map(fn ($item): array => [
                'backup_plan_item_id' => $item->id,
                'storage_item_id' => $item->storage_item_id,
                'mount_path' => $item->storageItem?->mount_path,
                'host_path' => $item->storageItem?->host_path,
                'reason' => 'no host path measured',
            ])
            ->values()
            ->all();
    }

    /**
     * Collect the host exclude paths from included plan items.
     *
     * Each plan item may carry an `excludes` array of {path, reason} entries.
     * Collects the `path` values from included items only, de-duplicated while
     * preserving first-seen order.
     */
    /**
     * @return list<string>
     */
    private function getExcludes(BackupPlan $plan): array
    {
        return array_values(array_map('strval', array_filter(
            $plan->autoExcludes()->pluck('path')->all(),
            'is_string'
        )));
    }

    /**
     * Detect database containers on the server.
     *
     * @return list<array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null, service: string, compose_project: string}>
     */
    private function detectDatabases(Server $server): array
    {
        // `docker ps -q` (not `--format '{{json .}}'`): the ID list is split on
        // whitespace below, which would fragment per-line JSON objects. Same pattern
        // as StorageDiscoveryService.
        $psResult = $this->executor->execute($server, 'docker ps -q');

        if ($psResult->failed() || trim($psResult->stdout) === '') {
            return [];
        }

        $containerIds = array_filter(preg_split('/\s+/', trim($psResult->stdout)) ?: []);
        $inspectResult = $this->executor->execute(
            $server,
            "docker inspect --format '{{json .}}' ".implode(' ', $containerIds)
        );

        if ($inspectResult->failed()) {
            return [];
        }

        return DatabaseContainerDetector::detect(implode("\n", $this->withoutOwnedContainerLines($inspectResult->stdout)));
    }

    /**
     * Drop inspect lines for Stratum-owned containers before database detection.
     *
     * DatabaseContainerDetector re-parses the raw JSON lines, so filtering the
     * parsed container array is not enough: the owned line must never reach it.
     *
     * @return list<string>
     */
    private function withoutOwnedContainerLines(string $inspectOutput): array
    {
        $lines = [];

        foreach (preg_split('/\r?\n/', trim($inspectOutput)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $data = json_decode($line, true);
            if (! is_array($data)) {
                $lines[] = $line;

                continue;
            }

            $config = is_array($data['Config'] ?? null) ? $data['Config'] : [];
            $labels = is_array($config['Labels'] ?? null) ? $config['Labels'] : [];
            $composeProject = $labels['com.docker.compose.project'] ?? null;
            $containerName = ltrim((string) ($data['Name'] ?? ''), '/');

            if (StratumOwnedContainer::isOwned($labels, $containerName, is_string($composeProject) ? $composeProject : null)) {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Drop Stratum-owned containers from a parsed container list.
     *
     * @param  list<array<string, mixed>>  $containers
     * @return list<array<string, mixed>>
     */
    private function withoutOwnedContainers(array $containers): array
    {
        return array_values(array_filter($containers, function (array $container): bool {
            $labels = is_array($container['labels'] ?? null) ? $container['labels'] : [];
            $composeProject = $labels['com.docker.compose.project'] ?? null;
            $containerName = is_string($container['container_name'] ?? null) ? $container['container_name'] : '';

            return ! StratumOwnedContainer::isOwned($labels, $containerName, is_string($composeProject) ? $composeProject : null);
        }));
    }

    /**
     * Capture container image references and refresh runtime environments.
     *
     * Runs `docker ps -q` then `docker inspect --format '{{json .}}'` over the IDs,
     * parses with ContainerMountParser, and:
     * - Updates each Application by (server_id, container_name) with runtime_env,
     *   compose labels, image, and image_digest.
     * - Returns structured result for the backup manifest.
     *
     * Best-effort, never-throw: any failure is logged and returned with
     * status 'failed' — a failed capture must never fail a backup.
     *
     * @return array{status: 'ok'|'failed', reason: string|null, containers: list<array{application_id: int|null, container_name: string, compose_project: string|null, compose_working_dir: string|null, compose_service: string|null, image: string, image_digest: string|null, image_id: string|null}>}
     */
    private function refreshCapturedRuntimeEnvs(Server $server): array
    {
        try {
            $psResult = $this->executor->execute($server, 'docker ps -q');

            if ($psResult->failed() || trim($psResult->stdout) === '') {
                return ['status' => 'ok', 'reason' => null, 'containers' => []];
            }

            $containerIds = array_filter(preg_split('/\s+/', trim($psResult->stdout)) ?: []);
            if (empty($containerIds)) {
                return ['status' => 'ok', 'reason' => null, 'containers' => []];
            }

            $inspectResult = $this->executor->execute(
                $server,
                "docker inspect --format '{{json .}}' ".implode(' ', $containerIds)
            );

            if ($inspectResult->failed()) {
                return [
                    'status' => 'failed',
                    'reason' => 'docker inspect command failed: '.$inspectResult->stderr,
                    'containers' => [],
                ];
            }

            $containers = $this->withoutOwnedContainers(
                $this->imageDigestResolver->resolve($server, ContainerMountParser::parse($inspectResult->stdout)),
            );

            // Map compose fields from labels to match BackupImageReferences::capture() expected input
            $mappedContainers = array_map(function (array $container): array {
                $labels = $container['labels'];

                return [
                    'container_name' => $container['container_name'],
                    'image' => $container['image'],
                    'image_digest' => $container['image_digest'],
                    'image_id' => $container['image_id'] ?? null,
                    'compose_project' => $labels['com.docker.compose.project'] ?? null,
                    'compose_working_dir' => $labels['com.docker.compose.project.working_dir'] ?? null,
                    'compose_service' => $labels['com.docker.compose.service'] ?? null,
                ];
            }, $containers);

            // Load applications for matching
            $applications = Application::where('server_id', $server->getKey())
                ->whereNotNull('container_name')
                ->get();

            // Build capture entries
            $entries = BackupImageReferences::capture($mappedContainers, $applications);

            // Update Application rows with image and image_digest alongside runtime_env
            foreach ($entries as $entry) {
                if ($entry['application_id'] === null) {
                    continue;
                }

                Application::where('server_id', $server->getKey())
                    ->where('id', $entry['application_id'])
                    ->update([
                        'image' => $entry['image'] !== '' ? $entry['image'] : null,
                        'image_digest' => $entry['image_digest'] ?? null,
                    ]);
            }

            // Also update runtime_env and compose labels (preserves existing behavior)
            foreach ($containers as $container) {
                $containerName = $container['container_name'];
                if ($containerName === '') {
                    continue;
                }

                $env = $container['env'];
                $labels = $container['labels'];

                $updateData = [
                    'runtime_env' => $env,
                    'compose_project' => $labels['com.docker.compose.project'] ?? null,
                    'compose_working_dir' => $labels['com.docker.compose.project.working_dir'] ?? null,
                    'compose_config_files' => isset($labels['com.docker.compose.project.config_files'])
                        ? array_map('trim', explode(',', $labels['com.docker.compose.project.config_files']))
                        : null,
                ];

                Application::where('server_id', $server->getKey())
                    ->where('container_name', $containerName)
                    ->update($updateData);
            }

            return ['status' => 'ok', 'reason' => null, 'containers' => $entries];
        } catch (\Throwable $e) {
            Log::warning('Failed to capture image references', [
                'server_id' => $server->getKey(),
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'reason' => $e->getMessage(),
                'containers' => [],
            ];
        }
    }

    /**
     * Build the staging directory path for database dumps.
     */
    private function buildStagingDir(int $serverId, int $backupId): string
    {
        $baseDir = Config::get('backup.staging_dir');

        return "{$baseDir}/{$serverId}/{$backupId}/dumps";
    }

    /**
     * Build the staging directory path for compose files.
     */
    private function buildComposeStagingDir(int $serverId, int $backupId): string
    {
        $baseDir = Config::get('backup.staging_dir');

        return "{$baseDir}/{$serverId}/{$backupId}/compose";
    }

    /**
     * Best-effort cleanup of staging directory.
     */
    private function cleanupStagingDir(Server $server, string $stagingDir): void
    {
        $baseDir = Config::get('backup.staging_dir');
        // Only clean up our specific run directory, not the base
        if (str_starts_with($stagingDir, $baseDir.'/')) {
            // Route removal through RootTree so both staging trees are removed via the
            // module's root-container command; best-effort, ignore the boolean.
            $this->rootTree->remove($server, $stagingDir);
        }
    }
}
