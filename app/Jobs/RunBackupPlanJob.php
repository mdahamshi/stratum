<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Notifications\BackupFailedNotification;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticJsonParser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Job to run a backup plan against a destination.
 *
 * Delegates to BackupRunner and ensures any throwable flips an existing
 * RUNNING backup row to FAILED. This job is what the manual-trigger UI
 * will dispatch; schedules are handled separately in Phase 6.
 *
 * When the dispatch site already created the row (manual trigger, GF-25c),
 * `backupId` carries that identity so the runner ADOPTS the QUEUED row
 * instead of creating a second one. The scheduled path dispatches without
 * an id and keeps the runner's create-on-run behaviour.
 */
class RunBackupPlanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $planId,
        public int $destinationId,
        public ?int $backupId = null,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('backup');
    }

    public function handle(BackupRunner $runner): void
    {
        $plan = BackupPlan::with('server')->findOrFail($this->planId);
        $destination = BackupDestination::findOrFail($this->destinationId);
        $server = $plan->server;

        if ($server === null) {
            Log::error('Backup plan has no server', ['plan_id' => $this->planId]);

            return;
        }

        // Fail closed: a handed-off row that no longer exists must not silently
        // fall back to creating a fresh one.
        $queuedBackup = $this->backupId !== null
            ? Backup::findOrFail($this->backupId)
            : null;

        try {
            $runner->run($server, $destination, $plan, $queuedBackup);
        } catch (\Throwable $e) {
            // Ensure this job's own RUNNING row is marked FAILED. With a handed-off
            // row that is the row it was given; the scheduled path has to look it up
            // by server/destination.
            $runningBackup = $queuedBackup !== null
                ? Backup::whereKey($queuedBackup->getKey())
                    ->where('status', BackupStatus::RUNNING)
                    ->first()
                : Backup::where('server_id', $server->getKey())
                    ->where('destination_id', $destination->getKey())
                    ->where('status', BackupStatus::RUNNING)
                    ->first();

            if ($runningBackup !== null) {
                $errorManifest = $runningBackup->manifest ?? [];
                $errorManifest['error'] = ResticJsonParser::tailErrorOutput($e->getMessage());

                $runningBackup->update([
                    'status' => BackupStatus::FAILED,
                    'completed_at' => now(),
                    'manifest' => $errorManifest,
                ]);

                Notification::send(
                    $runningBackup->server->user,
                    new BackupFailedNotification($runningBackup)
                );
            }

            Log::error('Backup run failed', [
                'plan_id' => $this->planId,
                'destination_id' => $this->destinationId,
                'backup_id' => $this->backupId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
