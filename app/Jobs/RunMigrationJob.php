<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticJsonParser;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job to run a migration in one of two source modes:
 *
 * - Fresh mode (`$backupId === null`): take a fresh backup of the source
 *   server to its preferred destination, then restore it onto the target.
 *   Guards 4-6 (finalized plan, preferred destination, no RUNNING backup)
 *   apply only here and the source is contacted via BackupRunner.
 * - Backup mode (`$backupId !== null`): migrate from an existing completed
 *   backup without contacting the source server at all — the source may be
 *   down. Only the backup's ownership, status, snapshot id, and destination
 *   are validated.
 *
 * Shared for both modes: guard 1 (servers share user_id), guard 2 (target is
 * not the source), guard 3 (target CONNECTED), the
 * StaleInFlightRestoreReaper::reap($target) call, and guard 7 (no
 * QUEUED/RUNNING Restore executing on the target). The Restore row shape is
 * identical in both modes — server_id = source, backup_id, target_server_id =
 * target, restore_databases = true, restore_persistent = true, status QUEUED —
 * followed by a RunRestoreJob dispatch with the restore id.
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

    public function __construct(
        public int $sourceServerId,
        public int $targetServerId,
        public ?int $backupId = null,
        public bool $deployAfterRestore = true,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('backup');
    }

    public function handle(BackupRunner $runner): void
    {
        $source = Server::with('preferredBackupDestination')->findOrFail($this->sourceServerId);
        $target = Server::findOrFail($this->targetServerId);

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

        if ($this->backupId === null) {
            // Fresh mode: back up the source to its preferred destination.
            // Guards 4-6 apply only here; the source is contacted.

            // Guard 4: Source's newest finalized, unblocked plan. Deliberately the
            // shared newest-by-finalized_at contract — not newest-by-id + predicate,
            // which could name a later-generated but earlier-finalized plan.
            $latestPlan = BackupPlan::latestFinalizedFor($source);
            if ($latestPlan === null) {
                throw new \InvalidArgumentException(
                    "Source server {$source->getKey()} has no finalized backup plan"
                );
            }

            // Guard 5: Source has preferred_backup_destination_id set
            if ($source->preferred_backup_destination_id === null) {
                throw new \InvalidArgumentException(
                    "Source server {$source->getKey()} has no preferred backup destination"
                );
            }

            // Guard 6: No RUNNING Backup exists for (source, destination)
            $destination = $source->preferredBackupDestination;
            if ($destination === null) {
                throw new \InvalidArgumentException(
                    "Source server {$source->getKey()}'s preferred backup destination not found"
                );
            }

            $repository = BackupRepository::where('server_id', $source->getKey())
                ->where('backup_destination_id', $destination->getKey())
                ->first();

            $runningBackup = Backup::where('server_id', $source->getKey())
                ->where('repository_id', $repository?->getKey())
                ->where('status', BackupStatus::RUNNING)
                ->exists();

            if ($runningBackup) {
                throw new \InvalidArgumentException(
                    "A RUNNING backup already exists for source server {$source->getKey()} and destination {$destination->getKey()}"
                );
            }
        } else {
            // Backup mode: migrate from an existing completed backup. The source
            // server is never contacted.
            $backup = Backup::with(['repository.destination'])->findOrFail($this->backupId);

            if ($backup->server_id !== $source->getKey()) {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} does not belong to source server {$source->getKey()}"
                );
            }

            if ($backup->status !== BackupStatus::COMPLETED) {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} is not COMPLETED"
                );
            }

            if ($backup->snapshot_id === null || $backup->snapshot_id === '') {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} has no snapshot id"
                );
            }

            if ($backup->repository === null) {
                throw new \RuntimeException(
                    "Backup {$backup->getKey()} repository not found"
                );
            }

            if ($backup->repository->destination->user_id !== $source->user_id) {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} destination is not owned by the source user"
                );
            }

            if (! Backup::restorable()->whereKey($backup->getKey())->exists()) {
                throw new \InvalidArgumentException(
                    "Backup {$backup->getKey()} is not restorable"
                );
            }
        }

        // Reap orphaned QUEUED/RUNNING restores for the target server BEFORE
        // the in-flight guard — a stranded row would otherwise refuse the very
        // migration that could clear it.
        app(StaleInFlightRestoreReaper::class)->reap($target);

        // Guard 7: No Restore executingOn(target) in QUEUED or RUNNING status
        $executingRestore = Restore::executingOn($target)
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();

        if ($executingRestore) {
            throw new \InvalidArgumentException(
                "A QUEUED or RUNNING restore already exists executing on target server {$target->getKey()}"
            );
        }

        // Happy path: create Restore row, dispatch RunRestoreJob
        try {
            if ($this->backupId === null) {
                $backup = $runner->run($source, $destination, $latestPlan);
            }

            // Create Restore row. Catch unique violation from the partial unique
            // index — if a concurrent request already created a QUEUED/RUNNING
            // restore executing on this target server, throw the same exception
            // the application-level guard (Guard 7) throws.
            try {
                $restore = Restore::create([
                    'server_id' => $source->getKey(),
                    'backup_id' => $backup->getKey(),
                    'target_server_id' => $target->getKey(),
                    'restore_databases' => true,
                    'restore_persistent' => true,
                    'deploy_after_restore' => $this->deployAfterRestore,
                    'status' => RestoreStatus::QUEUED,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                throw new \InvalidArgumentException(
                    "A QUEUED or RUNNING restore already exists executing on target server {$target->getKey()}"
                );
            }

            RunRestoreJob::dispatch($restore->getKey());
        } catch (\Throwable $e) {
            // If a Restore row was created, mark it FAILED
            if (isset($restore)) {
                $errorMessage = ResticJsonParser::tailErrorOutput($e->getMessage());

                $restore->fresh()->update([
                    'status' => RestoreStatus::FAILED,
                    'completed_at' => now(),
                    'error' => $errorMessage,
                ]);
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
