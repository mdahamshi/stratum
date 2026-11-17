<?php

namespace App\Jobs;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\BackupRepository;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Support\BackupRepositoryPurgeLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PurgeBackupRepositoryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; stays below the `cleanup` Horizon supervisor (7200s). */
    public int $timeout = 7000;

    /** One attempt: purge is destructive and not idempotent in intent. */
    public int $tries = 1;

    /** Two hours: a repository purge holds the job-unique lock long enough to serialize. */
    public int $uniqueFor = 7200;

    public function uniqueId(): string
    {
        return BackupRepositoryPurgeLock::key($this->backupRepositoryId);
    }

    public function __construct(
        public int $backupRepositoryId,
        public int $userId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public function handle(BackupRunner $runner, ResticRepository $resticRepository, ResticWrapper $wrapper, AuditLogger $audit): void
    {
        $repository = BackupRepository::with(['server', 'destination'])->find($this->backupRepositoryId);

        if ($repository === null) {
            Log::info('PurgeBackupRepositoryJob: repository not found, skipping', [
                'backup_repository_id' => $this->backupRepositoryId,
            ]);

            return;
        }

        $lock = Cache::lock(BackupRepositoryPurgeLock::key($repository->id), BackupRepositoryPurgeLock::TTL);

        if (! $lock->get()) {
            Log::info('PurgeBackupRepositoryJob: purge already in progress for repository, skipping', [
                'backup_repository_id' => $repository->id,
            ]);

            return;
        }

        try {
            if (! $repository->isOwnedBy($this->userId)) {
                $audit->record(
                    AuditAction::REPOSITORY_PURGE,
                    AuditResult::FAILURE,
                    BackupRepository::class,
                    $repository->id,
                    $repository->path,
                    ['error' => 'The repository does not belong to the acting user.'],
                    $this->userId,
                );

                throw new RuntimeException('The repository does not belong to the acting user.');
            }

            $refusal = $repository->purgeRefusal();

            if ($refusal !== null) {
                $audit->record(AuditAction::REPOSITORY_PURGE, AuditResult::FAILURE, BackupRepository::class, $repository->id, $repository->path, ['error' => $refusal], $this->userId);

                throw new RuntimeException($refusal);
            }

            try {
                $env = $resticRepository->build($repository)['env'];
            } catch (\Throwable $e) {
                $audit->record(
                    AuditAction::REPOSITORY_PURGE,
                    AuditResult::FAILURE,
                    BackupRepository::class,
                    $repository->id,
                    $repository->path,
                    ['error' => $e->getMessage()],
                    $this->userId,
                );

                throw $e;
            }

            try {
                $wrapper->purgeRepository($repository->server, $env);
            } catch (\Throwable $e) {
                $audit->record(
                    AuditAction::REPOSITORY_PURGE,
                    AuditResult::FAILURE,
                    BackupRepository::class,
                    $repository->id,
                    $repository->path,
                    ['error' => $e->getMessage()],
                    $this->userId,
                );

                throw $e;
            }

            $audit->record(
                AuditAction::REPOSITORY_PURGE,
                AuditResult::SUCCESS,
                BackupRepository::class,
                $repository->id,
                $repository->path,
                ['snapshot_scope' => 'all', 'repository_id' => $repository->id],
                $this->userId,
            );

            $repository->update(['purged_at' => Carbon::now()]);
        } finally {
            $lock->release();
        }
    }
}
