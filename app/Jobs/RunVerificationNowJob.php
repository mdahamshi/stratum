<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Verification\StaleInFlightVerificationReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * On-demand verification trigger — the trigger half only.
 *
 * Creates a QUEUED row for the given kind and dispatches RunVerificationJob, which
 * is the single entry point that actually executes a verification run (the
 * scheduled creation jobs dispatch it too). Create-QUEUED-before-dispatch per
 * docs/adr/0001: the run is visible in history even if no worker ever picks it up.
 */
class RunVerificationNowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 1 attempt: the whole body is a guard, a row insert and a dispatch —
     * nothing here is worth re-running, and a retry would only race the row
     * the first attempt already left behind.
     */
    public int $tries = 1;

    /** Trigger-only job; the real work runs on RunVerificationJob's ceiling. */
    public int $timeout = 60;

    public function __construct(
        public int $serverId,
        public VerificationRunKind $kind = VerificationRunKind::RESTORE_TEST,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('verification');
    }

    public function handle(StaleInFlightVerificationReaper $reaper): void
    {
        $server = Server::findOrFail($this->serverId);

        // Reap stale in-flight rows BEFORE the guard below. A stranded QUEUED row
        // (lost job) or a dead RUNNING row would otherwise refuse this very
        // dispatch, and RunVerificationJob's own reaper never gets the chance to
        // clear it — the refusal happens out here, before that job ever runs.
        $reaper->reap($server, $this->kind);

        // Concurrency guard: no-op when a run of this kind is already QUEUED or RUNNING
        $inFlightRun = VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', $this->kind)
            ->whereIn('status', [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING])
            ->first();

        if ($inFlightRun !== null) {
            Log::warning('RunVerificationNowJob skipped: {:kind} already in progress', [
                'server_id' => $server->getKey(),
                'existing_run_id' => $inFlightRun->getKey(),
                'existing_status' => $inFlightRun->status->value,
                'kind' => $this->kind->value,
            ]);

            return;
        }

        // Create QUEUED run.
        // Catch unique violation from the partial unique index — if a concurrent
        // request already created a QUEUED/RUNNING row for this (server, kind),
        // silently no-op (same as the application-level guard above).
        try {
            $run = VerificationRun::create([
                'server_id' => $server->getKey(),
                'kind' => $this->kind,
                'status' => VerificationRunStatus::QUEUED,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('RunVerificationNowJob skipped: {:kind} already in progress (race)', [
                'server_id' => $server->getKey(),
                'kind' => $this->kind->value,
            ]);

            return;
        }

        RunVerificationJob::dispatch($run->id);
    }
}
