<?php

namespace App\Services\Deploy;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Reaping\InFlightReaper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Deploy-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one restore's deployment rows (or, when given a server, every restore
 * executing on that server). Both arms key the reap threshold on
 * `deploy.reap_threshold_seconds` (RunDeploymentJob's 7200s timeout + 900s
 * margin). Both arms key on `updated_at`: the heartbeat that moves at every
 * transition, so fresh rows are safe and terminal rows are never touched.
 *
 * DB-only: no SSH, no host interaction.
 */
class StaleInFlightDeploymentReaper
{
    public function __construct(
        private readonly InFlightReaper $reaper = new InFlightReaper,
    ) {}

    /**
     * Reap every stale PENDING/RUNNING deployment row in scope.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(mixed $scope = null): int
    {
        return $this->reapRows($scope)->count();
    }

    /**
     * @return EloquentCollection<int, Model> The rows flipped to FAILED
     */
    public function reapRows(mixed $scope = null): EloquentCollection
    {
        $baseScope = function () use ($scope): Builder {
            $query = Deployment::query();

            if ($scope instanceof Restore) {
                $query->where('restore_id', $scope->getKey());
            } elseif ($scope instanceof Server) {
                $query->whereHas('restore', function ($restoreQuery) use ($scope): void {
                    $restoreQuery
                        ->where('server_id', $scope->getKey())
                        ->orWhere('target_server_id', $scope->getKey());
                });
            } elseif (is_int($scope) || is_string($scope)) {
                $server = Server::find($scope);
                if ($server !== null) {
                    $query->whereHas('restore', function ($restoreQuery) use ($server): void {
                        $restoreQuery
                            ->where('server_id', $server->getKey())
                            ->orWhere('target_server_id', $server->getKey());
                    });
                } else {
                    $query->where('restore_id', $scope);
                }
            }

            return $query;
        };

        $reaped = $this->reaper->reapRows(
            scope: $baseScope,
            runningStatus: DeploymentStatus::RUNNING,
            queuedStatus: DeploymentStatus::PENDING,
            failedStatus: DeploymentStatus::FAILED,
            heartbeatColumn: 'updated_at',
            errorField: 'error',
            errorFieldHoldsJson: false,
            thresholdKey: 'deploy.reap_threshold_seconds',
            fallbackKey: 'deploy.reap_threshold_seconds',
            fallbackDefault: 8100,
            runningNote: 'orphaned run — process died mid-run; auto-reaped',
            queuedNote: 'queued run never picked up — reaped',
            queuedColumn: 'updated_at',
        );

        // Stamp completed_at the way MigrationDeployer's failure paths do.
        foreach ($reaped as $row) {
            $row->update([
                'phase' => null,
                'log_tail' => null,
                'completed_at' => now(),
            ]);
        }

        return $reaped;
    }
}
