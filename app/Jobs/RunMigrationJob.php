<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticJsonParser;
use App\Services\Restore\CanceledRestoreException;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job to run a migration after confirmMigration has already created BOTH rows.
 *
 * - Fresh mode (the backup row is QUEUED): fill the pre-created backup row by
 *   running BackupRunner into it, then hand the pre-created restore row to
 *   RunRestoreJob. The plan-finality and destination re-checks run here because
 *   confirmMigration performed them too, but the state can change between
 *   confirm and dispatch.
 * - Backup mode (the backup row is already COMPLETED): migrate from that
 *   existing backup without contacting the source server at all.
 *
 * Shared for both modes: guard 1 (servers share user_id), guard 2 (target is
 * not the source), guard 3 (target CONNECTED), the
 * StaleInFlightRestoreReaper::reap($target) call, and the guard 7 race
 * re-check (no other QUEUED/RUNNING Restore executing on the target; the row
 * this run owns is exempt). Any throwable marks the owned rows FAILED so the
 * history card surfaces the failure instead of leaving them QUEUED.
 *
 * Mirrors RunBackupPlanJob's queue setup and exception handling.
 */
class RunMigrationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Wall-clock ceiling; matches the `backup` Horizon supervisor (backup + restore). */
    public int $timeout = 7200;

    /** One attempt: the whole pipeline is not idempotent. */
    public int $tries = 1;

    public int $sourceServerId;

    public int $targetServerId;

    public int $backupId;

    public int $restoreId;

    public bool $deployAfterRestore;

    /**
     * Strict shape: confirmMigration is the only dispatcher and always
     * supplies both ids. Both rows (Backup QUEUED + Restore QUEUED) exist
     * from confirm time, so the job adopts them instead of creating them.
     */
    public function __construct(
        int $sourceServerId,
        int $targetServerId,
        int $backupId,
        int $restoreId,
        bool $deployAfterRestore = true,
    ) {
        $this->sourceServerId = $sourceServerId;
        $this->targetServerId = $targetServerId;
        $this->backupId = $backupId;
        $this->restoreId = $restoreId;
        $this->deployAfterRestore = $deployAfterRestore;

        $this->onConnection('redis-long');
        $this->onQueue('backup');
    }

    public function handle(BackupRunner $runner): void
    {
        $source = Server::with('preferredBackupDestination')->findOrFail($this->sourceServerId);
        $target = Server::findOrFail($this->targetServerId);

        try {
            // Both rows were created at confirm time. Adopt them here; the
            // backup row's status selects fresh mode (QUEUED=fill it) from
            // backup mode (COMPLETED=use it as-is).
            $restore = Restore::findOrFail($this->restoreId);
            $backup = Backup::with(['repository.destination'])->findOrFail($this->backupId);

            $freshMode = $backup->status === BackupStatus::QUEUED;

            $destination = null;
            $latestPlan = null;

            // Guard 1: Both servers exist and share the same user_id
            if ($source->user_id !== $target->user_id) {
                throw new \InvalidArgumentException(
                    "Source server {$source->getKey()} and target server {$target->getKey()} do not share the same user"
                );
            }

            // Guard 2: Target is not the source
            if ($source->is($target)) {
                throw new \InvalidArgumentException(
                    "Target server {$target->getKey()} cannot be the same as source server {$source->getKey()}"
                );
            }

            // Guard 3: Target connection_status is CONNECTED
            if ($target->connection_status !== ServerConnectionStatus::CONNECTED) {
                throw new \InvalidArgumentException(
                    "Target server {$target->getKey()} is not CONNECTED (current: {$target->connection_status->value})"
                );
            }

            if ($freshMode) {
                // Fresh mode: fill the pre-created backup row. The plan and
                // destination were validated at confirm time; re-check them
                // because the state can change before dispatch.
                $latestPlan = BackupPlan::findOrFail($backup->plan_id);

                if ($latestPlan->finalized_at === null || $latestPlan->blocked_reason !== null) {
                    throw new \InvalidArgumentException(
                        "Backup plan {$latestPlan->getKey()} is not finalized: ".($latestPlan->blocked_reason ?? 'no finalized_at')
                    );
                }

                $destination = $backup->repository?->destination;
                if ($destination === null) {
                    throw new \InvalidArgumentException(
                        "Source server {$source->getKey()}'s preferred backup destination not found"
                    );
                }

                // Guard 6 (race re-check): no other RUNNING backup for this
                // repository. The owned QUEUED row is exempt.
                $runningBackup = Backup::where('server_id', $source->getKey())
                    ->where('repository_id', $backup->repository_id)
                    ->where('status', BackupStatus::RUNNING)
                    ->whereKeyNot($backup->getKey())
                    ->exists();

                if ($runningBackup) {
                    throw new \InvalidArgumentException(
                        "A RUNNING backup already exists for source server {$source->getKey()} and destination {$destination->getKey()}"
                    );
                }
            }

            // Reap orphaned QUEUED/RUNNING restores for the target server BEFORE
            // the in-flight guard — a stranded row would otherwise refuse the very
            // migration that could clear it.
            app(StaleInFlightRestoreReaper::class)->reap($target);

            // Guard 7 (race re-check): no OTHER Restore executingOn(target) in
            // QUEUED or RUNNING status. The row this run owns is exempt.
            $executingRestore = Restore::executingOn($target)
                ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
                ->whereKeyNot($restore->getKey())
                ->exists();

            if ($executingRestore) {
                throw new \InvalidArgumentException(
                    "A QUEUED or RUNNING restore already exists executing on target server {$target->getKey()}"
                );
            }

            // Happy path: fill the backup (fresh only) then dispatch the restore.
            if ($freshMode) {
                $backup = $runner->run($source, $destination, $latestPlan, $backup, $this->restoreId);
            }

            RunRestoreJob::dispatch($restore->getKey());
        } catch (\Throwable $e) {
            // Only flip a backup row this run is still filling (QUEUED or
            // RUNNING). A COMPLETED row is either backup mode's pre-existing
            // user selection or a fresh row the runner already finished — a
            // later restore-side failure must leave it exactly as the runner
            // left it. CANCELED is subsumed (neither QUEUED nor RUNNING).
            if (isset($backup)) {
                $freshBackup = $backup->fresh();
                if ($freshBackup !== null && in_array($freshBackup->status, [BackupStatus::QUEUED, BackupStatus::RUNNING], true)) {
                    $backup->update([
                        'status' => BackupStatus::FAILED,
                        'completed_at' => now(),
                    ]);
                }
            }

            // The restore row exists from confirm time; mark it FAILED too,
            // unless the run was canceled by the operator during the backup
            // phase — then it stays CANCELED.
            if (isset($restore)) {
                if ($e instanceof CanceledRestoreException) {
                    $restore->fresh()->update([
                        'status' => RestoreStatus::CANCELED,
                        'completed_at' => now(),
                        'error' => null,
                    ]);
                } else {
                    $errorMessage = ResticJsonParser::failureReason($e->getMessage());

                    $restore->fresh()->update([
                        'status' => RestoreStatus::FAILED,
                        'completed_at' => now(),
                        'error' => $errorMessage,
                    ]);
                }
            }

            if ($e instanceof CanceledRestoreException) {
                Log::info('Migration canceled by operator', [
                    'source_server_id' => $source->getKey(),
                    'target_server_id' => $target->getKey(),
                ]);

                return;
            }

            Log::error('Migration run failed', [
                'source_server_id' => $source->getKey(),
                'target_server_id' => $target->getKey(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
