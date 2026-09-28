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
 */
class RunBackupPlanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $planId,
        public int $destinationId,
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

        try {
            $runner->run($server, $destination, $plan);
        } catch (\Throwable $e) {
            // Ensure any RUNNING backup row for this server/destination is marked FAILED
            $runningBackup = Backup::where('server_id', $server->getKey())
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
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
