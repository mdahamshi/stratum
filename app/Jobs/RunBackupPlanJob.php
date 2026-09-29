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
 * When the dispatch site already created the row (manual trigger, GF-25c,
 * and scheduled path via CreateBackupJob GF-25g), `backupId` carries that
 * identity so the runner ADOPTS the QUEUED row instead of creating a second
 * one. Both paths now pass an id; the legacy server/destination fallback
 * remains only as a safety net.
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
            // Single failure-handling path:
            // - If we have a handed-off row (manual or scheduled via CreateBackupJob),
            //   re-read it fresh with NO status filter. The runner may have already
            //   flipped it to FAILED (keep its error tail, just notify) or it may
            //   have adopted it (started_at set) and then thrown (flip, write tail, notify).
            //   If the row is still QUEUED with started_at=null, the throw was a
            //   pre-adoption guard (not-finalized, one-in-flight) — do not mark FAILED.
            // - If no handed row (legacy scheduled path), fall back to the
            //   server/destination + RUNNING lookup.
            //
            // Exactly ONE notification per failed run.
            if ($queuedBackup !== null) {
                $freshBackup = Backup::whereKey($queuedBackup->getKey())->first();

                if ($freshBackup !== null) {
                    if ($freshBackup->status === BackupStatus::FAILED) {
                        // Runner already flipped it — keep its error tail, just notify.
                        Notification::send(
                            $freshBackup->server->user,
                            new BackupFailedNotification($freshBackup)
                        );
                    } elseif ($freshBackup->status === BackupStatus::RUNNING) {
                        // Runner adopted it (flipped to RUNNING, set started_at) then threw.
                        // Flip to FAILED, write error tail, then notify.
                        $errorManifest = $freshBackup->manifest ?? [];
                        $errorManifest['error'] = ResticJsonParser::tailErrorOutput($e->getMessage());

                        $freshBackup->update([
                            'status' => BackupStatus::FAILED,
                            'completed_at' => now(),
                            'manifest' => $errorManifest,
                        ]);

                        Notification::send(
                            $freshBackup->server->user,
                            new BackupFailedNotification($freshBackup)
                        );
                    } elseif ($freshBackup->status === BackupStatus::QUEUED && $freshBackup->started_at !== null) {
                        // Runner adopted it but something went wrong before status flip.
                        // Treat same as RUNNING.
                        $errorManifest = $freshBackup->manifest ?? [];
                        $errorManifest['error'] = ResticJsonParser::tailErrorOutput($e->getMessage());

                        $freshBackup->update([
                            'status' => BackupStatus::FAILED,
                            'completed_at' => now(),
                            'manifest' => $errorManifest,
                        ]);

                        Notification::send(
                            $freshBackup->server->user,
                            new BackupFailedNotification($freshBackup)
                        );
                    }
                    // If QUEUED with started_at=null: pre-adoption guard throw (not-finalized,
                    // one-in-flight). Do not mark FAILED — the run was blocked, not failed.
                    // If COMPLETED: not a failure path.
                }
            } else {
                // Legacy scheduled path (no backupId handed): find the RUNNING row by
                // server/destination. This path is deprecated but kept for safety.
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
