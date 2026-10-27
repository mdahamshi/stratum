<?php

namespace App\Jobs;

use App\Models\Restore;
use App\Services\Deploy\MigrationDeployer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Deploys a completed migration restore.
 *
 * Runs after a Restore marked with deploy_after_restore completes successfully.
 * Mirrors RunRestoreJob's queue setup: redis-long connection, restore queue,
 * 2-hour timeout, one attempt. The MigrationDeployer owns all guard logic
 * (deploy_after_restore flag, COMPLETED status, target server presence);
 * this job adds none.
 */
class RunDeploymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `restore` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: deployment is not idempotent. */
    public int $tries = 1;

    public function __construct(
        public int $restoreId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('restore');
    }

    public function handle(MigrationDeployer $deployer): void
    {
        $restore = Restore::with(['server', 'backup', 'targetServer'])
            ->findOrFail($this->restoreId);

        $deployer->deploy($restore);
    }
}
