<?php

namespace App\Jobs;

use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that runs restic forget --prune on each destination with retention configured.
 *
 * Runs daily via Laravel Scheduler. For each destination the user owns with retention
 * values set, determines every server that has backups for that destination and
 * executes restic forget via the BackupRunner's restic wrapper once per server.
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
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
        $servers = $this->findAllServersForDestination($destination, $userId);

        if ($servers->isEmpty()) {
            Log::info('CleanupOldBackupsJob: no server with backups for destination, skipping', [
                'destination_id' => $destination->id,
            ]);

            return;
        }

        foreach ($servers as $server) {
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
    }

    /**
     * Find all servers that have backups for the given destination (user-scoped).
     *
     * One destination is routinely shared by several servers (each server's
     * preferred_backup_destination_id may point at it), and the restic repo holds
     * every server's snapshots. Retention therefore has to be enforced per server:
     * `ResticWrapper::forget` stamps `--host stratum-<serverId>`, so one forget
     * per server prunes only that server's own snapshots.
     *
     * @return Collection<int, Server>
     */
    private function findAllServersForDestination(BackupDestination $destination, int $userId): Collection
    {
        return Server::query()
            ->where('user_id', $userId)
            ->whereHas('backups', fn ($query) => $query->where('destination_id', $destination->id))
            ->orderBy('id')
            ->get();
    }
}
