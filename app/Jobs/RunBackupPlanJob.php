<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Notifications\BackupFailedNotification;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticJsonParser;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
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
 * one. Every production site passes an id; the legacy server/destination
 * fallback has been removed since backupId is now required.
 */
class RunBackupPlanJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `backup` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: adoption is fail-closed and not idempotent. */
    public int $tries = 1;

    public function __construct(
        public int $planId,
        public int $destinationId,
        public int $backupId,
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

        $queuedBackup = Backup::findOrFail($this->backupId);

        try {
            $runner->run($server, $destination, $plan, $queuedBackup);
        } catch (\Throwable $e) {
            // Single failure-handling path:
            // - We always have a handed-off row (backupId is required, no legacy fallback).
            //   Re-read it fresh with NO status filter. The runner may have already
            //   flipped it to FAILED (keep its error tail, just notify) or it may
            //   have adopted it (started_at set) and then threw (flip, write tail, notify).
            //   If the row is still QUEUED with started_at=null, the throw was a
            //   pre-adoption guard (not-finalized, one-in-flight) — do not mark FAILED.
            $freshBackup = Backup::whereKey($queuedBackup->getKey())->first();

            if ($freshBackup !== null) {
                if ($freshBackup->status === BackupStatus::CANCELED) {
                    // Canceled by operator mid-run: leave the row CANCELED.
                } elseif ($freshBackup->status === BackupStatus::FAILED) {
                    // Runner already flipped it — keep its error tail, just notify.
                    $this->sendBackupFailedNotificationIfNotAlreadySentToday($freshBackup);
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

                    $this->sendBackupFailedNotificationIfNotAlreadySentToday($freshBackup);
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

                    $this->sendBackupFailedNotificationIfNotAlreadySentToday($freshBackup);
                }
                // If QUEUED with started_at=null: pre-adoption guard throw (not-finalized,
                // one-in-flight). Do not mark FAILED — the run was blocked, not failed.
                // If COMPLETED: not a failure path.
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

    /**
     * Send a BackupFailedNotification with once-per-plan-per-day caching.
     */
    private function sendBackupFailedNotificationIfNotAlreadySentToday(Backup $backup): void
    {
        $planId = $backup->plan_id;
        $today = Carbon::now()->toDateString();
        $cacheKey = sprintf('backup-fail-notified:%d:%s', $planId, $today);

        // Cache::add returns true only if the key was actually added (first writer wins)
        if (Cache::add($cacheKey, true, Carbon::now()->copy()->endOfDay())) {
            Notification::send(
                $backup->server->user,
                new BackupFailedNotification($backup)
            );
        }
    }
}
