<?php

namespace App\Jobs;

use App\Models\BackupRepository;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that dispatches one CleanupBackupRepositoryJob per repository.
 */
class CleanupOldBackupsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `cleanup` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: restic forget is idempotent and re-running would re-prune. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public function handle(): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CleanupOldBackupsJob: no users found, skipping');

            return;
        }

        foreach ($userIds as $userId) {
            $this->processUser((int) $userId);
        }
    }

    /**
     * @return list<int>
     */
    private function resolveUserIds(): array
    {
        if ($this->userId !== null) {
            return [$this->userId];
        }

        return array_values(User::query()->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    private function processUser(int $userId): void
    {
        $repositories = BackupRepository::query()
            ->whereHas('server', fn ($query) => $query->where('user_id', $userId))
            ->whereHas('backups')
            ->get();

        foreach ($repositories as $repository) {
            CleanupBackupRepositoryJob::dispatch($repository->getKey());
        }
    }
}
