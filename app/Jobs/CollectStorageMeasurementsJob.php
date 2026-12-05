<?php

namespace App\Jobs;

use App\Enums\AlertType;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\ConnectionException;
use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\AlertDedup;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\RemoteInventoryDriftCheck;
use App\Services\Measurements\StorageMeasurementCollector;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled hourly job that collects storage measurements and evaluates alerts.
 *
 * Fans out per user then per server (mirroring CreateIntegrityVerificationRunsJob).
 * For each measured server, invokes AlertEvaluator::evaluate(server) so measurement
 * and evaluation are one pipeline.
 */
class CollectStorageMeasurementsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Sane ceiling for measuring all volumes on a host. */
    public int $timeout = 3600;

    /** One attempt: measurements are idempotent per server, re-running is fine but not needed. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {
        // Route onto the redis-long connection (AUD-08-01): the default `redis`
        // connection's retry_after is 90s, far below this job's 3600s timeout, so a
        // still-running hourly fleet-wide measurement would be re-reserved and
        // executed concurrently by a second worker. redis-long's retry_after (8100s)
        // covers the run, mirroring ServerDiscoveryJob.
        $this->onConnection('redis-long');
        // The `cleanup` supervisor (config/horizon.php) consumes this maintenance
        // queue on redis-long with a 7200s timeout, so the job is actually picked up
        // and never killed mid-run.
        $this->onQueue('cleanup');
    }

    public function handle(
        StorageMeasurementCollector $collector,
        AlertEvaluator $evaluator,
        RemoteInventoryDriftCheck $driftCheck,
    ): void {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CollectStorageMeasurementsJob: no users found, skipping');

            return;
        }

        $totalServers = 0;
        $totalMeasured = 0;

        foreach ($userIds as $userId) {
            $result = $this->processUser($collector, $evaluator, $driftCheck, (int) $userId);
            $totalServers += $result['servers'];
            $totalMeasured += $result['measured'];
        }

        Log::info('CollectStorageMeasurementsJob: completed', [
            'total_servers' => $totalServers,
            'total_measured' => $totalMeasured,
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
     * @return array{servers: int, measured: int}
     */
    private function processUser(
        StorageMeasurementCollector $collector,
        AlertEvaluator $evaluator,
        RemoteInventoryDriftCheck $driftCheck,
        int $userId,
    ): array {
        $servers = Server::where('user_id', $userId)
            ->where('connection_status', ServerConnectionStatus::CONNECTED)
            ->get();

        $serversCount = 0;
        $measuredCount = 0;

        foreach ($servers as $server) {
            try {
                $result = $collector->collect($server);

                Alert::query()
                    ->where('server_id', $server->getKey())
                    ->where('alert_type', AlertType::SERVER_UNREACHABLE)
                    ->delete();

                $itemsMeasured = $result['items_measured'] + $result['volumes_measured'];

                if ($itemsMeasured > 0 || $result['mounts_measured'] > 0) {
                    $evaluator->evaluate($server);
                    $measuredCount++;
                }

                $serversCount++;
            } catch (\Throwable $e) {
                Log::error('CollectStorageMeasurementsJob: server measurement failed', [
                    'server_id' => $server->id,
                    'exception' => $e,
                ]);

                if ($e instanceof ConnectionException) {
                    $dedupKey = sprintf('server_unreachable:%s', $server->id);

                    $hours = (int) config('alerts.unreachable.dedup_hours', 24);

                    // Shared guard: window dedup + per-key dismissal check lives in
                    // AlertDedup. SERVER_UNREACHABLE is still NOT dismissible via the
                    // UI (action rejects it) — the 9-day invisibility precedent means
                    // an unreachable server must keep nagging until reachable.
                    $isSilenced = app(AlertDedup::class)->silenced($server, $dedupKey, $hours);

                    if (! $isSilenced) {
                        Alert::create([
                            'server_id' => $server->id,
                            'alert_type' => AlertType::SERVER_UNREACHABLE,
                            'storage_item_id' => null,
                            'message' => 'Server unreachable — storage measurement failed',
                            'context' => ['error' => $e->getMessage()],
                            'dedup_key' => $dedupKey,
                        ]);
                    }
                }
            }

            $server->refresh();

            if ($server->connection_status !== ServerConnectionStatus::CONNECTED) {
                continue;
            }

            try {
                $driftCheck->check($server);
            } catch (\Throwable $e) {
                Log::error('CollectStorageMeasurementsJob: drift check failed', [
                    'server_id' => $server->id,
                    'exception' => $e,
                ]);
            }
        }

        if ($serversCount === 0) {
            Log::info('CollectStorageMeasurementsJob: no connected servers for user', [
                'user_id' => $userId,
            ]);
        } else {
            Log::info('CollectStorageMeasurementsJob: processed servers for user', [
                'user_id' => $userId,
                'servers' => $serversCount,
                'measured' => $measuredCount,
            ]);
        }

        return [
            'servers' => $serversCount,
            'measured' => $measuredCount,
        ];
    }
}
