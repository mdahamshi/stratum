<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\RestoreStatus;
use App\Enums\RestoreTreeKind;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Backup\ResticWrapper;
use App\Services\Shared\RootTree;
use App\Support\DfOutputParser;
use App\Support\ShellQuote;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates a single restore run: resolves include filters from the
 * snapshot's own paths, runs restic restore into a fresh target, and marks
 * the Restore row COMPLETED. Exception-safe: any throwable is propagated to
 * the job which flips the row to FAILED.
 *
 * Restores are NEVER in-place (architecture rule 9) — data lands in a fresh
 * directory under `restore.base_dir`, with the original tree recreated
 * beneath it.
 *
 * The same `finally` tears the tree down on every terminal path: a COMPLETED
 * run keeps it (it is the delivered data), a FAILED one has it removed by the
 * shared retention policy (RestoreTreeRetention) because a partial tree is
 * never deliverable.
 *
 * Auditing: the SUCCESS and FAILURE audit rows are written beside the two
 * status writes that produce them, so one run yields exactly one row — a
 * restore refused by a guard is an outcome too, and is recorded as FAILURE.
 *
 * Pre-flight disk-space gate: full-snapshot restores (include_paths === null)
 * are refused before any tree is written when the target filesystem cannot
 * hold the snapshot size plus `restore.min_free_bytes` headroom. Path-selected
 * restores are not size-gated in v1.
 *
 * Explicit-path mode (include_paths):
 * When Restore.include_paths is non-null, it REPLACES the component-preset
 * include derivation (resolveIncludes). Semantics:
 * - include_paths === [] throws InvalidArgumentException — an explicit
 *   selection of nothing is an error, never "restore everything".
 * - include_paths === null → existing component-preset behavior byte-identical.
 * - Every path is validated against the SNAPSHOT, not the user's string:
 *   must be absolute (starts with '/'), no '..' segments, and must exist as a
 *   listed node — existence proof via ResticWrapper::listDirectory probes
 *   (per-parent directory). Any path not in the snapshot is rejected loudly
 *   (InvalidArgumentException listing the rejected paths), never best-effort.
 *   The list is deduplicated.
 * - GLOB LITERAL: restic --include arguments are treated as glob patterns, so
 *   * ? [ ] can match more than intended. This runner backslash-escapes glob
 *   metacharacters (backslash, *, ?, [, ]) in each validated path BEFORE
 *   shell-quoting, so restic receives literal paths. Proven live against the
 *   pinned restic 0.19.1: a sibling path that merely matches the unescaped
 *   glob IS restored by restic, and is NOT restored once escaped.
 * - --target stays buildTargetPath() always; a user-supplied target_path is
 *   never used (P2-13); selecting paths never changes the target.
 * - Audit: include_paths_count (int) is added to the restore.run audit
 *   context in BOTH the SUCCESS and FAILURE arms — count only, no paths, no
 *   secrets.
 * - Restic materializes the parent directory chain of an included path under
 *   the target (e.g. including /srv/app/data creates target/srv/app/data with
 *   all intermediate directories). Confirmed live against the pinned
 *   restic/restic (0.19.1): a restore of `--include /data/test\*glob` into a
 *   fresh target produced only `target/data/test*glob/...` — the intermediate
 *   `data` directory was created by restic, not by us.
 */
class RestoreRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
        protected RestoreTreeRetention $retention,
        protected AuditLogger $audit,
        protected ExecutionAlerts $alerts = new ExecutionAlerts,
        protected ?RootTree $rootTree = null,
    ) {
        $this->rootTree ??= new RootTree($this->executor);
    }

    /**
     * Build a fresh, collision-proof target directory for a restore.
     *
     * Deterministic per restore row so the status view can derive the path
     * even while the run is still QUEUED.
     *
     * Keys the server segment by the execution host id.
     */
    public function buildTargetPath(Restore $restore, ?Server $executionServer = null): string
    {
        $base = Config::get('restore.base_dir', '/var/tmp/stratum/restores');
        $serverId = $executionServer?->getKey() ?? $restore->server_id;

        return "{$base}/{$serverId}/{$restore->backup_id}/{$restore->getKey()}";
    }

    /**
     * Resolve the include filters for a restore from the snapshot's own paths.
     *
     * A backup snapshot stores each backed-up absolute mount path PLUS the
     * db-dump staging dir. Database-only restores the dump dir; persistent-only
     * restores every snapshot path except the dump dir; both restores
     * everything (empty include list).
     *
     * snapshotPaths() runs on the EXECUTION host, but the db-dump dir string
     * stays derived from the SOURCE server id (D4 staged dumps under
     * staging_dir / <source server id> / <backup id> / dumps).
     *
     * @return list<string>
     */
    public function resolveIncludes(Server $sourceServer, Backup $backup, Restore $restore, ?Server $executionServer = null): array
    {
        $restoreDatabases = $restore->restore_databases;
        $restorePersistent = $restore->restore_persistent;

        if (! $restoreDatabases && ! $restorePersistent) {
            throw new \InvalidArgumentException('Select at least one component to restore');
        }

        $executionServer ??= $sourceServer;

        $snapshotPaths = $this->resticWrapper->snapshotPaths($executionServer, $backup->snapshot_id, $this->resticRepository->build($backup->repository)['env']);

        $dumpDir = $this->buildDumpDirPath($sourceServer, $backup);

        if ($restoreDatabases && $restorePersistent) {
            return [];
        }

        if ($restoreDatabases) {
            return [$dumpDir];
        }

        return array_values(array_map(
            'strval',
            array_filter($snapshotPaths, fn (string $path): bool => $path !== $dumpDir),
        ));
    }

    /**
     * Resolve include filters, honoring explicit include_paths when provided.
     *
     * If $restore->include_paths is non-null, it REPLACES the component-preset
     * derivation entirely. The explicit list is validated against the snapshot:
     * - Must not be empty (throws InvalidArgumentException)
     * - Each path must be absolute (starts with '/')
     * - Each path must not contain '..' segments
     * - Each path must exist in the snapshot (verified via listDirectory on its parent)
     * - Duplicates are removed
     *
     * If $restore->include_paths is null, delegates to resolveIncludes() for
     * byte-identical component-preset behavior.
     *
     * @param  array<string, string>  $env
     * @return list<string> Validated, deduplicated, glob-escaped paths ready for restic --include
     *
     * @throws \InvalidArgumentException If include_paths is empty array or any path fails validation
     * @throws ResticRepositoryBusyException If a snapshot listing is denied by a repo lock
     * @throws \RuntimeException If a snapshot listing times out or the executor fails
     */
    public function resolveIncludesWithExplicit(Server $sourceServer, Backup $backup, Restore $restore, ?Server $executionServer, array $env): array
    {
        $explicitPaths = $restore->include_paths;

        // Null → component-preset behavior (byte-identical)
        if ($explicitPaths === null) {
            return $this->resolveIncludes($sourceServer, $backup, $restore, $executionServer);
        }

        // Empty array → error (explicit selection of nothing is never "restore everything")
        if ($explicitPaths === []) {
            throw new \InvalidArgumentException('include_paths must not be an empty array; use null for component-preset behavior');
        }

        // Hard server-side cap (the same one the file browser enforces): a
        // forged/hostile include_paths list must never inflate a restore with
        // thousands of paths, whatever the client-side component allowed.
        $maxSelected = (int) Config::get('restore.browse_max_selected', 50);

        if (count($explicitPaths) > $maxSelected) {
            throw new \InvalidArgumentException(
                "include_paths exceeds the browse_max_selected cap of {$maxSelected}"
            );
        }

        $executionServer ??= $sourceServer;

        // Get snapshot paths for existence validation
        $snapshotPaths = $this->resticWrapper->snapshotPaths($executionServer, $backup->snapshot_id, $env);

        // Build a lookup set of all snapshot path roots for quick prefix checks
        $snapshotRootSet = array_fill_keys($snapshotPaths, true);

        $validated = [];
        $rejected = [];

        foreach ($explicitPaths as $path) {
            $path = (string) $path;

            // Dedupe early
            if (isset($validated[$path])) {
                continue;
            }

            // Validate: must be absolute
            if (! str_starts_with($path, '/')) {
                $rejected[] = $path;

                continue;
            }

            // Validate: no '..' segments
            if (str_contains($path, '..')) {
                $rejected[] = $path;

                continue;
            }

            // Validate: must exist in snapshot (as exact path or under a snapshot root)
            $exists = $this->pathExistsInSnapshot($path, $snapshotPaths, $snapshotRootSet, $executionServer, $backup->snapshot_id, $env);

            if (! $exists) {
                $rejected[] = $path;

                continue;
            }

            $validated[$path] = $this->escapeGlobMetacharacters($path);
        }

        if ($rejected !== []) {
            throw new \InvalidArgumentException('The following include_paths do not exist in the snapshot: '.implode(', ', $rejected));
        }

        return array_values($validated);
    }

    /**
     * Check if a path exists in the snapshot.
     *
     * A path exists if it exactly matches a snapshot root, or is a direct
     * child named by its parent's listing in the snapshot (via listDirectory).
     * There is NO best-effort fallback: a listing that fails to run — a busy
     * repository (ResticRepositoryBusyException), a timeout, any executor error
     * — propagates so the row FAILs loudly rather than validating a path we
     * could not prove. A path counts as existing ONLY when the parent listing
     * succeeds and names its basename.
     *
     * @param  list<string>  $snapshotPaths
     * @param  array<string, true>  $snapshotRootSet
     * @param  array<string, string>  $env
     *
     * @throws ResticRepositoryBusyException If the repository is locked
     * @throws \RuntimeException If the listing times out or the executor fails
     */
    private function pathExistsInSnapshot(string $path, array $snapshotPaths, array $snapshotRootSet, Server $executionServer, string $snapshotId, array $env): bool
    {
        // Exact match to a snapshot root
        if (isset($snapshotRootSet[$path])) {
            return true;
        }

        // Check if path is under any snapshot root
        foreach ($snapshotPaths as $root) {
            if (str_starts_with($path, $root.'/')) {
                // Prove the path exists by listing its parent directory. The
                // listing is authoritative: if it cannot run, or it runs but
                // does not name the basename, the path is not validated.
                $listing = $this->resticWrapper->listDirectory($executionServer, $snapshotId, dirname($path), $env);
                $names = array_column($listing['entries'], 'name');

                return in_array(basename($path), $names, true);
            }
        }

        return false;
    }

    /**
     * Escape glob metacharacters for restic --include literal matching.
     *
     * Restic treats --include patterns as glob patterns where *, ?, [, ] are
     * metacharacters. To pass a literal path, we backslash-escape these
     * characters BEFORE shell-quoting. Proven live against the pinned
     * restic/restic (0.19.1): a sibling path that merely matches the
     * unescaped glob is NOT restored once the metacharacter is escaped.
     *
     * The escape sequence is: \ → \\, * → \*, ? → \?, [ → \[, ] → \]
     * (Order matters: escape backslash first to avoid double-escaping)
     */
    private function escapeGlobMetacharacters(string $path): string
    {
        // Escape backslash first, then glob metacharacters
        $path = str_replace('\\', '\\\\', $path);
        $path = str_replace('*', '\\*', $path);
        $path = str_replace('?', '\\?', $path);
        $path = str_replace('[', '\\[', $path);
        $path = str_replace(']', '\\]', $path);

        return $path;
    }

    /**
     * Run the restore in a job-owned RUNNING row.
     *
     * @throws \InvalidArgumentException If the backup is not restorable, or target server no longer exists, or explicit include_paths validation fails
     * @throws \RuntimeException On executor/restic failure
     */
    public function run(Restore $restore): void
    {
        $sourceServer = $restore->server;
        $backup = $restore->backup;

        if ($backup->repository === null) {
            throw new \RuntimeException("Backup {$backup->getKey()} has no repository");
        }

        $executionServer = null;
        $target = null;
        $includePathsCount = 0;

        try {
            // Compute execution host: targetServer when target_server_id is set, else sourceServer
            $executionServer = $restore->target_server_id !== null
                ? $restore->targetServer
                : $sourceServer;

            // Guard: target server deleted (relation resolves to null)
            if ($restore->target_server_id !== null && $executionServer === null) {
                throw new \InvalidArgumentException('target server no longer exists');
            }

            // Purge cutoff: refuse backups completed at or before their repository's purge
            if ($backup->repository->purged_at !== null && $backup->completed_at !== null) {
                /** @var Carbon $backupCompletedAt */
                $backupCompletedAt = $backup->completed_at;
                /** @var Carbon $repositoryPurgedAt */
                $repositoryPurgedAt = $backup->repository->purged_at;
                if ($backupCompletedAt->lte($repositoryPurgedAt)) {
                    throw new \InvalidArgumentException(
                        "Backup {$backup->getKey()} is not restorable: it was completed on {$backupCompletedAt->toIso8601String()} which is at or before the repository was purged on {$repositoryPurgedAt->toIso8601String()}"
                    );
                }
            }

            // R7: only a COMPLETED backup with a known snapshot is restorable
            if ($backup->status->value !== 'completed' || $backup->snapshot_id === null || $backup->snapshot_id === '') {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} is not restorable: status {$backup->status->value}, snapshot ".($backup->snapshot_id ?? 'none')
                );
            }

            $env = $this->resticRepository->build($backup->repository)['env'];

            // Resolve includes: explicit include_paths REPLACES component-preset derivation
            $includes = $this->resolveIncludesWithExplicit($sourceServer, $backup, $restore, $executionServer, $env);

            $includePathsCount = count($includes);

            // --target is ALWAYS buildTargetPath(); user-supplied target_path is never used (P2-13)
            $target = $this->buildTargetPath($restore, $executionServer);
            $restore->update(['target_path' => $target]);

            // Pre-flight disk-space gate: refuse a full-snapshot restore that
            // cannot fit on the target filesystem before any tree is written.
            // Path-selected restores (include_paths !== null) are NOT size-gated
            // in v1 — their written bytes can be far smaller than the snapshot.
            if ($restore->include_paths === null) {
                $base = rtrim((string) Config::get('restore.base_dir', '/var/tmp/stratum/restores'), '/');
                // Pre-create base_dir through RootTree so the df probe measures the
                // target disk rather than / when base_dir did not yet exist.
                $this->rootTree->prepare($executionServer, $base);
                $dfResult = $this->executor->execute($executionServer, 'df -Pk '.ShellQuote::quote($base).' 2>/dev/null || df -Pk /');

                $freeBytes = DfOutputParser::parseAvailableBytes($dfResult->stdout);
                $snapshotBytes = (int) ($backup->manifest['snapshot']['total_bytes'] ?? 0);
                $requiredBytes = max(0, $snapshotBytes)
                    + max(0, (int) Config::get('restore.min_free_bytes', 2 * 1024 * 1024 * 1024));

                if ($freeBytes !== null && $freeBytes < $requiredBytes) {
                    throw new \RuntimeException(sprintf(
                        'Insufficient disk space for restore: snapshot %d bytes, required headroom %d bytes, %d bytes free on %s',
                        $snapshotBytes,
                        $requiredBytes,
                        $freeBytes,
                        $base,
                    ));
                }
            }

            // Pass the restore ID for heartbeat updates during polling (P1-7 / 17k)
            /** @var list<string> $includesList */
            $includesList = $includes;

            // Prepare the restore target boundary (mkdir -p + non-recursive chown)
            // through RootTree before restic writes into it as root.
            $this->rootTree->prepare($executionServer, $target);

            $this->resticWrapper->restore($executionServer, $backup->snapshot_id, $target, $env, $includesList, $restore->getKey());

            $completedAt = now();
            $restore->update([
                'status' => RestoreStatus::COMPLETED,
                'completed_at' => $completedAt,
                'error' => null,
            ]);

            try {
                app(ComposeBundleBuilder::class)->persistWarnings($restore);
            } catch (\Throwable $e) {
                Log::warning('compose warning persistence failed', [
                    'restore_id' => $restore->getKey(),
                    'reason' => $e->getMessage(),
                ]);
            }

            // Audit the outcome next to the status write that produced it.
            $this->audit->record(
                AuditAction::RESTORE_RUN,
                AuditResult::SUCCESS,
                Restore::class,
                $restore->getKey(),
                "Restore #{$restore->getKey()} for {$sourceServer->name}",
                [
                    'restore_id' => $restore->getKey(),
                    'server_id' => $restore->server_id,
                    'backup_id' => $restore->backup_id,
                    'include_paths_count' => $includePathsCount,
                ],
                $sourceServer->user_id,
            );

            $startedAt = $restore->started_at;
            $durationSeconds = $startedAt ? (int) $completedAt->diffInSeconds($startedAt, true) : null;
            $this->alerts->completion($restore, 'Restore completed', [
                'duration_seconds' => $durationSeconds,
                'target_path' => $target,
            ]);
        } catch (\Throwable $e) {
            $isCanceled = $e instanceof CanceledRestoreException;

            if ($isCanceled) {
                // A canceled run must stay CANCELED (already flipped by the
                // operator). Do not overwrite the row, and skip the failure
                // audit/alert noise.
                throw $e;
            }

            // Same scrubbed tail the FAILED row stores, so the audit row and
            // the restore row can never disagree about what went wrong.
            $error = ResticJsonParser::failureReason($e->getMessage());

            $failedAt = now();
            $restore->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => $failedAt,
                'error' => $error,
            ]);

            $this->audit->record(
                AuditAction::RESTORE_RUN,
                AuditResult::FAILURE,
                Restore::class,
                $restore->getKey(),
                "Restore #{$restore->getKey()} for {$sourceServer->name}",
                [
                    'restore_id' => $restore->getKey(),
                    'server_id' => $restore->server_id,
                    'backup_id' => $restore->backup_id,
                    'include_paths_count' => $includePathsCount,
                    'error' => $error,
                ],
                $sourceServer->user_id,
            );

            $this->alerts->failure(AlertType::RESTORE_FAILED, $restore, 'Restore failed', [
                'error' => $error,
                'target_path' => $target,
            ]);

            throw $e;
        } finally {
            // A FAILED run leaves a partial copy of a whole snapshot at
            // target_path — never the data the user asked for, always a
            // full-snapshot disk leak — so the shared retention policy removes
            // it here. A COMPLETED run's tree IS the delivered data and is left
            // alone. Only a run that got as far as choosing a target has
            // anything to tear down.
            if ($executionServer !== null && $target !== null) {
                $this->retention->tearDown(
                    $executionServer,
                    $target,
                    RestoreTreeKind::RESTORE_TARGET,
                    $restore->status === RestoreStatus::COMPLETED,
                );
            }

            // Only disconnect if we resolved an execution server
            if ($executionServer !== null) {
                $this->executor->disconnect($executionServer);
            }
        }
    }

    /**
     * The db-dump staging path inside the snapshot for a backup.
     */
    private function buildDumpDirPath(Server $server, Backup $backup): string
    {
        $stagingDir = Config::get('backup.staging_dir');

        return "{$stagingDir}/{$server->getKey()}/{$backup->getKey()}/dumps";
    }
}
