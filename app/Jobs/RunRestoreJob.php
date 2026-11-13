<?php

namespace App\Jobs;

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Services\Backup\ResticJsonParser;
use App\Services\Restore\CanceledRestoreException;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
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

    /** Wall-clock ceiling; matches the `restore` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: adoption is fail-closed and not idempotent. */
    public int $tries = 1;

    public function __construct(
        public int $restoreId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('restore');
    }

    public function handle(RestoreRunner $runner, StaleInFlightRestoreReaper $reaper): void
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

        // Reap orphaned QUEUED/RUNNING restores for this server BEFORE the
        // adoption guard — a stranded row would otherwise refuse the very run
        // that could clear it.
        $server = $restore->server;
        $reaper->reap($server);

        // Race guard: catch unique violation from the partial unique index.
        // If a concurrent job already flipped another row to RUNNING for this
        // server (and target_server_id scope), the index blocks our UPDATE —
        // surface the same "already in flight" path the application-level guard takes.
        try {
            $restore->update([
                'status' => RestoreStatus::RUNNING,
                'started_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('RunRestoreJob skipped: restore already in progress (race)', [
                'restore_id' => $restore->getKey(),
                'server_id' => $restore->server_id,
                'backup_id' => $restore->backup_id,
            ]);

            return;
        }

        try {
            $runner->run($restore);
        } catch (CanceledRestoreException $e) {
            // A canceled run: the row is already terminal CANCELED (flipped by
            // the operator's cancel action). Do not overwrite it, do not write
            // error/completed_at, and swallow so the queue sees success.
            Log::info('Restore canceled by operator', [
                'restore_id' => $restore->getKey(),
            ]);

            return;
        } catch (\Throwable $e) {
            // Safety net: RestoreRunner already marks FAILED, but ensure the
            // row is never left RUNNING after a throwable.
            $restore->fresh()->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
                'error' => $restore->fresh()->error ?? ResticJsonParser::failureReason($e->getMessage()),
            ]);

            Log::error('Restore run failed', [
                'restore_id' => $restore->getKey(),
                'server_id' => $restore->server_id,
                'backup_id' => $restore->backup_id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        // Post-restore deploy trigger
        $fresh = $restore->fresh();
        if ($fresh->status === RestoreStatus::COMPLETED && $fresh->deploy_after_restore) {
            RunDeploymentJob::dispatch($fresh->getKey());
        }
    }
}
