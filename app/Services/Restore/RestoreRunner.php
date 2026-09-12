<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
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
 */
class RestoreRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
    ) {}

    /**
     * Build a fresh, collision-proof target directory for a restore.
     *
     * Deterministic per restore row so the status view can derive the path
     * even while the run is still QUEUED.
     */
    public function buildTargetPath(Restore $restore): string
    {
        $base = Config::get('restore.base_dir', '/var/tmp/stratum/restores');

        return "{$base}/{$restore->server_id}/{$restore->backup_id}/{$restore->getKey()}";
    }

    /**
     * Resolve the include filters for a restore from the snapshot's own paths.
     *
     * A backup snapshot stores each backed-up absolute mount path PLUS the
     * db-dump staging dir. Database-only restores the dump dir; persistent-only
     * restores every snapshot path except the dump dir; both restores
     * everything (empty include list).
     *
     * @return list<string>
     */
    public function resolveIncludes(Server $server, Backup $backup, Restore $restore): array
    {
        $restoreDatabases = $restore->restore_databases;
        $restorePersistent = $restore->restore_persistent;

        if (! $restoreDatabases && ! $restorePersistent) {
            throw new \InvalidArgumentException('Select at least one component to restore');
        }

        $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $this->resticRepository->build($backup->destination)['env']);

        $dumpDir = $this->buildDumpDirPath($server, $backup);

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
     * @throws \InvalidArgumentException If the backup is not restorable
     * @throws \RuntimeException On executor/restic failure
     */
    public function run(Restore $restore): void
    {
        $server = $restore->server;
        $backup = $restore->backup;

        try {
            // R7: only a COMPLETED backup with a known snapshot is restorable
            if ($backup->status->value !== 'completed' || $backup->snapshot_id === null || $backup->snapshot_id === '') {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} is not restorable: status {$backup->status->value}, snapshot ".($backup->snapshot_id ?? 'none')
                );
            }

            $env = $this->resticRepository->build($backup->destination)['env'];

            // The snapshot's own paths define what "persistent vs database" means
            $includes = $this->resolveIncludes($server, $backup, $restore);

            $target = $restore->target_path;

            if ($target === null || $target === '') {
                $restore->update(['target_path' => $this->buildTargetPath($restore)]);
                $target = $restore->fresh()->target_path;
            }

            $this->resticWrapper->restore($server, $backup->snapshot_id, $target, $env, $includes);

            $restore->update([
                'status' => RestoreStatus::COMPLETED,
                'completed_at' => now(),
                'error' => null,
            ]);
        } catch (\Throwable $e) {
            $restore->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
                'error' => ResticJsonParser::tailErrorOutput($e->getMessage()),
            ]);

            throw $e;
        } finally {
            $this->executor->disconnect($server);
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
