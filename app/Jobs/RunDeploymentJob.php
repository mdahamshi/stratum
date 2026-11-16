<?php

namespace App\Jobs;

use App\Models\Restore;
use App\Services\Backup\ResticJsonParser;
use App\Services\Deploy\MigrationDeployer;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deploys a completed migration restore.
 *
 * Runs after a Restore marked with deploy_after_restore completes successfully.
 * Mirrors RunRestoreJob's queue setup: redis-long connection, restore queue,
 * 2-hour timeout, one attempt. The MigrationDeployer owns all guard logic
 * (deploy_after_restore flag, COMPLETED status, target server presence);
 * this job adds the pre-deploy reap of stale in-flight deployment rows
 * via StaleInFlightDeploymentReaper.
 *
 * Implements ShouldBeUnique to ensure only one live deployment per restore.
 * The unique lock TTL (14400s) exceeds the job timeout (7200s) so a duplicate
 * dispatch while the job is queued or running is a no-op.
 */
class RunDeploymentJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `restore` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: deployment is not idempotent. */
    public int $tries = 1;

    /** Unique lock TTL: 4 hours (exceeds 2-hour job timeout). */
    public int $uniqueFor = 14400;

    public function __construct(
        public int $restoreId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('restore');
    }

    /**
     * Unique identifier for the lock, based on the restore ID.
     */
    public function uniqueId(): string
    {
        return 'restore-'.$this->restoreId;
    }

    /**
     * Nullable `$reaper`: hand-built test runners keep their shape; production
     * resolves it from the container on first use (see `$reaper ??= app(...)`
     * below).
     */
    public function handle(MigrationDeployer $deployer, ?StaleInFlightDeploymentReaper $reaper = null): void
    {
        $reaper ??= app(StaleInFlightDeploymentReaper::class);

        $restore = Restore::with(['server', 'backup', 'targetServer'])
            ->findOrFail($this->restoreId);

        try {
            // Reap orphaned PENDING/RUNNING deployment rows for this restore before
            // any work — a stranded row must not wedge the retry/deploy path.
            $reaper->reap($restore);

            $deployer->deploy($restore);
        } catch (Throwable $e) {
            // Safety net: the pre-deploy reap (StaleInFlightDeploymentReaper::reap) and
            // MigrationDeployer::deploy() should not throw, but if either does, record a
            // durable whole-run failure and log it. Do not rethrow.
            $error = ResticJsonParser::tailErrorOutput($e->getMessage());

            $deployer->recordWholeRunFailure($restore, $e->getMessage());

            Log::error('RunDeploymentJob caught unexpected exception', [
                'restore_id' => $restore->id,
                'error' => $error,
                'exception' => $e::class,
            ]);
        }
    }
}
