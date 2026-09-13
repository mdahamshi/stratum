<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that runs restic forget --prune on each destination with retention configured.
 *
 * Runs daily via Laravel Scheduler. For each destination the user owns with retention
 * values set, determines the target server (most recent server with backups for that
 * destination) and executes restic forget via the BackupRunner's restic wrapper.
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 */
class CleanupOldBackupsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public ?int $userId = null,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public function handle(BackupRunner $runner): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CleanupOldBackupsJob: no users found, skipping');

            return;
        }

        foreach ($userIds as $userId) {
            $this->processUser((int) $userId, $runner);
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

    private function processUser(int $userId, BackupRunner $runner): void
    {
        // Find destinations with retention configured for this user
        $destinations = BackupDestination::query()
            ->where('user_id', $userId)
            ->whereNotNull('keep_daily')
            ->whereNotNull('keep_weekly')
            ->whereNotNull('keep_monthly')
            ->get();

        foreach ($destinations as $destination) {
            $this->cleanupDestination($destination, $runner, $userId);
        }
    }

    private function cleanupDestination(BackupDestination $destination, BackupRunner $runner, int $userId): void
    {
        // Find a server that has backups for this destination (most recent)
        $server = $this->findServerForDestination($destination, $userId);

        if (! $server) {
            Log::info('CleanupOldBackupsJob: no server with backups for destination, skipping', [
                'destination_id' => $destination->id,
            ]);

            return;
        }

        try {
            $prunedSnapshots = $runner->forget(
                $server,
                $destination,
                $destination->keep_daily,
                $destination->keep_weekly,
                $destination->keep_monthly,
            );

            Log::info('CleanupOldBackupsJob: completed restic forget', [
                'destination_id' => $destination->id,
                'server_id' => $server->id,
                'pruned_snapshots' => $prunedSnapshots,
            ]);
        } catch (\Throwable $e) {
            Log::error('CleanupOldBackupsJob: restic forget failed', [
                'destination_id' => $destination->id,
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Find a server that has backups for the given destination.
     * Returns the server with the most recent backup.
     */
    private function findServerForDestination(BackupDestination $destination, int $userId): ?Server
    {
        $backup = Backup::query()
            ->where('destination_id', $destination->id)
            ->whereHas('server', fn ($q) => $q->where('user_id', $userId))
            ->with('server')
            ->latest('started_at')
            ->first();

        return $backup?->server;
    }
}
