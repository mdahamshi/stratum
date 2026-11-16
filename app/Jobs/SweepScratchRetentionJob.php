<?php

namespace App\Jobs;

use App\Models\Server;
use App\Models\User;
use App\Services\Verification\ScratchRetentionSweeper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that sweeps expired scratch restore-test trees on each server.
 *
 * Runs daily via Laravel Scheduler (alongside SweepRestoreTreesJob). For each
 * server the user owns, invokes ScratchRetentionSweeper::sweep() to remove
 * scratch trees older than the retention window that no in-flight run keeps.
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 *
 * A failing server is logged and skipped, never rethrown: sweeping is
 * best-effort maintenance, and one unreachable host must not strand the
 * remaining servers' trees (same lesson as the cron loop's per-server catch).
 */
class SweepScratchRetentionJob implements ShouldQueue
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

    public function handle(ScratchRetentionSweeper $sweeper): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('SweepScratchRetentionJob: no users found, skipping');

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

    private function processUser(ScratchRetentionSweeper $sweeper, int $userId): void
    {
        $servers = Server::query()
            ->where('user_id', $userId)
            ->get();

        $totalSwept = 0;

        foreach ($servers as $server) {
            try {
                $base = rtrim((string) Config::get('restore.base_dir', '/var/tmp/stratum/restores'), '/');
                $root = $base."/scratch-test/{$server->getKey()}";

                $removed = $sweeper->sweep($server, $root);
                $count = count($removed);
                $totalSwept += $count;

                if ($count > 0) {
                    Log::info('SweepScratchRetentionJob: removed expired scratch trees', [
                        'server_id' => $server->id,
                        'removed_paths' => $removed,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('SweepScratchRetentionJob: sweep failed', [
                    'server_id' => $server->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('SweepScratchRetentionJob: completed', [
            'user_id' => $userId,
            'total_servers' => $servers->count(),
            'total_trees_removed' => $totalSwept,
        ]);
    }
}
