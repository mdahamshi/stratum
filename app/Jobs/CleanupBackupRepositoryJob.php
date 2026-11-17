<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\BackupRepository;
use App\Services\Backup\BackupRunner;
use App\Support\BackupRepositoryPurgeLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CleanupBackupRepositoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; stays below the `cleanup` Horizon supervisor (7200s). */
    public int $timeout = 7000;

    /** One attempt: restic forget is idempotent and re-running would re-prune. */
    public int $tries = 1;

    public function __construct(
        public int $backupRepositoryId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public function handle(BackupRunner $runner): void
    {
        $repository = BackupRepository::with(['server', 'destination'])->find($this->backupRepositoryId);

        if ($repository === null) {
            Log::info('CleanupBackupRepositoryJob: repository not found, skipping', [
                'backup_repository_id' => $this->backupRepositoryId,
            ]);

            return;
        }

        $lock = Cache::lock(BackupRepositoryPurgeLock::key($repository->id), BackupRepositoryPurgeLock::TTL);

        if (! $lock->get()) {
            Log::info('CleanupBackupRepositoryJob: cleanup already in progress for repository, skipping', [
                'backup_repository_id' => $repository->id,
            ]);

            return;
        }

        try {
            $prunedSnapshots = $runner->forget(
                $repository->server,
                $repository->destination,
                $repository->keep_daily,
                $repository->keep_weekly,
                $repository->keep_monthly,
                $repository,
            );

            if (! empty($prunedSnapshots)) {
                Backup::query()
                    ->where('repository_id', $repository->id)
                    ->whereIn('snapshot_id', $prunedSnapshots)
                    ->update(['pruned_at' => now()]);
            }

            Log::info('CleanupBackupRepositoryJob: pruned snapshots', [
                'backup_repository_id' => $repository->getKey(),
                'server_id' => $repository->server_id,
                'pruned_count' => count($prunedSnapshots),
            ]);
        } finally {
            $lock->release();
        }
    }
}
