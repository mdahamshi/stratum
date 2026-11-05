<?php

namespace App\Jobs;

use App\Enums\ServerConnectionStatus;
use App\Models\DailyMetricSnapshot;
use App\Models\Server;
use App\Models\User;
use App\Services\Metrics\MetricsCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled daily job that records a metric snapshot for each connected server.
 *
 * Fans out per user then per server. For each server, delegates to
 * MetricsCollector::collect() and upserts a DailyMetricSnapshot row keyed by
 * server_id + recorded_at (start-of-day).
 *
 * Re-dispatching the same day updates the existing row, does not duplicate.
 */
class RecordDailyMetricsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Quick job; metric collection per server is fast. */
    public int $timeout = 300;

    /** One attempt: updateOrCreate is idempotent per day. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {
        // Route onto the redis-long connection (AUD-08-01): the default `redis`
        // connection's retry_after is 90s, below this job's 300s timeout, so a
        // still-running daily snapshot could be re-reserved and executed
        // concurrently by a second worker. redis-long's retry_after (8100s) covers
        // the run, mirroring ServerDiscoveryJob.
        $this->onConnection('redis-long');
        // The `cleanup` supervisor (config/horizon.php) consumes this maintenance
        // queue on redis-long with a 7200s timeout, so the job is actually picked up
        // and never killed mid-run.
        $this->onQueue('cleanup');
    }

    public function handle(MetricsCollector $collector): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('RecordDailyMetricsJob: no users found, skipping');

            return;
        }

        $snapshotDate = Carbon::now()->startOfDay();
        $totalServers = 0;
        $totalSnapshots = 0;

        foreach ($userIds as $userId) {
            $result = $this->processUser($collector, (int) $userId, $snapshotDate);
            $totalServers += $result['servers'];
            $totalSnapshots += $result['snapshots'];
        }

        Log::info('RecordDailyMetricsJob: completed', [
            'total_servers' => $totalServers,
            'total_snapshots' => $totalSnapshots,
            'snapshot_date' => $snapshotDate->toDateString(),
        ]);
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

    /**
     * @return array{servers: int, snapshots: int}
     */
    private function processUser(
        MetricsCollector $collector,
        int $userId,
        Carbon $snapshotDate,
    ): array {
        $servers = Server::where('user_id', $userId)
            ->where('connection_status', ServerConnectionStatus::CONNECTED)
            ->get();

        $serversCount = 0;
        $snapshotsCount = 0;

        foreach ($servers as $server) {
            try {
                $metrics = $collector->collect($server);

                DailyMetricSnapshot::updateOrCreate(
                    [
                        'server_id' => $server->id,
                        'recorded_at' => $snapshotDate,
                    ],
                    $metrics,
                );

                $snapshotsCount++;
                $serversCount++;
            } catch (\Throwable $e) {
                Log::error('RecordDailyMetricsJob: server snapshot failed', [
                    'server_id' => $server->id,
                    'exception' => $e,
                ]);
            }
        }

        if ($serversCount === 0) {
            Log::info('RecordDailyMetricsJob: no connected servers for user', [
                'user_id' => $userId,
            ]);
        } else {
            Log::info('RecordDailyMetricsJob: processed servers for user', [
                'user_id' => $userId,
                'servers' => $serversCount,
                'snapshots' => $snapshotsCount,
            ]);
        }

        return [
            'servers' => $serversCount,
            'snapshots' => $snapshotsCount,
        ];
    }
}
