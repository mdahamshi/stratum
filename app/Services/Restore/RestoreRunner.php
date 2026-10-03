<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\RestoreStatus;
use App\Enums\RestoreTreeKind;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use Illuminate\Support\Facades\Config;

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
 */
class RestoreRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
        protected RestoreTreeRetention $retention,
        protected AuditLogger $audit,
    ) {}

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

        $snapshotPaths = $this->resticWrapper->snapshotPaths($executionServer, $backup->snapshot_id, $this->resticRepository->build($backup->destination)['env']);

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
     * Run the restore in a job-owned RUNNING row.
     *
     * @throws \InvalidArgumentException If the backup is not restorable, or target server no longer exists
     * @throws \RuntimeException On executor/restic failure
     */
    public function run(Restore $restore): void
    {
        $sourceServer = $restore->server;
        $backup = $restore->backup;
        $executionServer = null;
        $target = null;

        try {
            // Compute execution host: targetServer when target_server_id is set, else sourceServer
            $executionServer = $restore->target_server_id !== null
                ? $restore->targetServer
                : $sourceServer;

            // Guard: target server deleted (relation resolves to null)
            if ($restore->target_server_id !== null && $executionServer === null) {
                throw new \InvalidArgumentException('target server no longer exists');
            }

            // R7: only a COMPLETED backup with a known snapshot is restorable
            if ($backup->status->value !== 'completed' || $backup->snapshot_id === null || $backup->snapshot_id === '') {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} is not restorable: status {$backup->status->value}, snapshot ".($backup->snapshot_id ?? 'none')
                );
            }

            $env = $this->resticRepository->build($backup->destination)['env'];

            // The snapshot's own paths define what "persistent vs database" means
            $includes = $this->resolveIncludes($sourceServer, $backup, $restore, $executionServer);

            $target = $restore->target_path;

            if ($target === null || $target === '') {
                $restore->update(['target_path' => $this->buildTargetPath($restore, $executionServer)]);
                $target = $restore->fresh()->target_path;
            }

            // Pass the restore ID for heartbeat updates during polling (P1-7 / 17k)
            $this->resticWrapper->restore($executionServer, $backup->snapshot_id, $target, $env, $includes, $restore->getKey());

            $restore->update([
                'status' => RestoreStatus::COMPLETED,
                'completed_at' => now(),
                'error' => null,
            ]);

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
                ],
                $sourceServer->user_id,
            );
        } catch (\Throwable $e) {
            // Same scrubbed tail the FAILED row stores, so the audit row and
            // the restore row can never disagree about what went wrong.
            $error = ResticJsonParser::tailErrorOutput($e->getMessage());

            $restore->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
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
                    'error' => $error,
                ],
                $sourceServer->user_id,
            );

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
        $stagingDir = Config::get('backup.staging_dir', '/var/tmp/stratum');

        return "{$stagingDir}/{$server->getKey()}/{$backup->getKey()}/dumps";
    }
}
