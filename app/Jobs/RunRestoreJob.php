<?php

namespace App\Jobs;

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Services\Restore\RestoreRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Executes a QUEUED Restore row against its snapshot.
 *
 * Flips QUEUED→RUNNING (started_at) before delegating to RestoreRunner, which
 * owns COMPLETED/FAILED on the row. This job is what the Restore wizard
 * dispatches; it is a Horizon/worker concern, never a request-cycle action.
 */
class RunRestoreJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $restoreId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('restore');
    }

    public function handle(RestoreRunner $runner): void
    {
        $restore = Restore::with(['server', 'backup'])
            ->findOrFail($this->restoreId);

        // Only a QUEUED restore may start — double-dispatch is a no-op
        if ($restore->status !== RestoreStatus::QUEUED) {
            Log::warning('Restore job skipped: restore is not QUEUED', [
                'restore_id' => $restore->getKey(),
                'status' => $restore->status->value,
            ]);

            return;
        }

        $restore->update([
            'status' => RestoreStatus::RUNNING,
            'started_at' => now(),
        ]);

        try {
            $runner->run($restore);
        } catch (\Throwable $e) {
            // Safety net: RestoreRunner already marks FAILED, but ensure the
            // row is never left RUNNING after a throwable.
            $restore->fresh()->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
                'error' => $restore->fresh()->error ?? $e->getMessage(),
            ]);

            Log::error('Restore run failed', [
                'restore_id' => $restore->getKey(),
                'server_id' => $restore->server_id,
                'backup_id' => $restore->backup_id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
