<?php

namespace App\Jobs;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Backup;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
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
        return 'purge-repository-'.$this->backupRepositoryId;
    }

    public function __construct(
        public int $backupRepositoryId,
        public int $userId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public static function refusalReason(BackupRepository $repository): ?string
    {
        if ($repository->server->connection_status !== ServerConnectionStatus::CONNECTED) {
            return 'The repository server is not connected; reconnect the server before purging.';
        }

        if (Backup::where('repository_id', $repository->id)
            ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
            ->exists()) {
            return 'A backup is queued or running for this repository; wait for it to finish before purging.';
        }

        if (Restore::whereHas('backup', fn ($q) => $q->where('repository_id', $repository->id))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists()) {
            return 'A restore is queued or running for this repository; wait for it to finish before purging.';
        }

        return null;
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

        $lock = Cache::lock('purge-repository-'.$repository->id, 6900);

        if (! $lock->get()) {
            Log::info('PurgeBackupRepositoryJob: purge already in progress for repository, skipping', [
                'backup_repository_id' => $repository->id,
            ]);

            return;
        }

        try {
            if ($repository->server->user_id !== $this->userId) {
                throw new RuntimeException('The repository does not belong to the acting user.');
            }

            $refusal = self::refusalReason($repository);

            if ($refusal !== null) {
                $audit->record(AuditAction::REPOSITORY_PURGE, AuditResult::FAILURE, BackupRepository::class, $repository->id, $repository->path, ['error' => $refusal], $this->userId);

                throw new RuntimeException($refusal);
            }

            $env = $resticRepository->build($repository->destination, $repository)['env'];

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
        } finally {
            $lock->release();
        }
    }
}
