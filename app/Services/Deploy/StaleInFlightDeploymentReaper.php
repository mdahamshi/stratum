<?php

namespace App\Services\Deploy;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Services\Reaping\InFlightReaper;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deploy-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one restore's deployment rows. Keys the reap threshold on
 * `deploy.reap_threshold_seconds` (RunDeploymentJob's 7200s timeout + 900s
 * margin). Keys on `updated_at`: the heartbeat that moves at every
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
     * Reap every stale PENDING/RUNNING deployment row for the given restore.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Restore $restore): int
    {
        $reaped = $this->reaper->reapRows(
            scope: fn (): Builder => Deployment::query()->where('restore_id', $restore->getKey()),
            runningStatus: DeploymentStatus::RUNNING,
            queuedStatus: DeploymentStatus::PENDING,
            failedStatus: DeploymentStatus::FAILED,
            heartbeatColumn: 'updated_at',
            errorField: 'error',
            errorFieldHoldsJson: false,
            thresholdKey: 'deploy.reap_threshold_seconds',
            fallbackKey: 'deploy.reap_threshold_seconds',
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

        return $reaped->count();
    }
}
