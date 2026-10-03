<?php

namespace App\Jobs;

use App\Models\Server;
use App\Models\User;
use App\Services\Restore\RestoreTreeSweeper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that sweeps expired restore target trees on each server.
 *
 * Runs daily via Laravel Scheduler (alongside CleanupOldBackupsJob). For each
 * server the user owns, invokes RestoreTreeSweeper::sweep() to remove trees
 * older than the retention window that are not owned by an in-flight restore.
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 *
 * A failing server is logged and skipped, never rethrown: sweeping is
 * best-effort maintenance, and one unreachable host must not strand the
 * remaining servers' trees (same lesson as the cron loop's per-server catch).
 */
class SweepRestoreTreesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `cleanup` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: sweeping is idempotent and re-running would re-sweep. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('cleanup');
    }

    public function handle(RestoreTreeSweeper $sweeper): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('SweepRestoreTreesJob: no users found, skipping');

            return;
        }

        foreach ($userIds as $userId) {
            $this->processUser($sweeper, (int) $userId);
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

    private function processUser(RestoreTreeSweeper $sweeper, int $userId): void
    {
        $servers = Server::query()
            ->where('user_id', $userId)
            ->get();

        $totalSwept = 0;

        foreach ($servers as $server) {
            try {
                $removed = $sweeper->sweep($server);
                $count = count($removed);
                $totalSwept += $count;

                if ($count > 0) {
                    Log::info('SweepRestoreTreesJob: removed expired restore trees', [
                        'server_id' => $server->id,
                        'removed_paths' => $removed,
                    ]);
                }
            } catch (\Throwable $e) {
                // Log-and-continue: one unreachable server must not abort the
                // user's remaining servers (the cron-loop lesson from 17m —
                // rethrowing here skipped every later server for this user).
                // The per-server log names the failure and the server id.
                Log::error('SweepRestoreTreesJob: sweep failed', [
                    'server_id' => $server->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('SweepRestoreTreesJob: completed', [
            'user_id' => $userId,
            'total_servers' => $servers->count(),
            'total_trees_removed' => $totalSwept,
        ]);
    }
}
