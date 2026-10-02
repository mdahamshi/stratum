<?php

namespace App\Jobs;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * The ONE entry point that executes a verification run, for every producer:
 * the on-demand `RunVerificationNowJob` and both scheduled creation jobs.
 * Producers create the row QUEUED (no started_at) and hand the id over; this
 * job ADOPTS it — see docs/adr/0001 for the create-QUEUED-before-dispatch
 * pattern this follows.
 *
 * Routed onto the `verification` queue on the `redis-long` connection, which
 * `config/horizon.php` consumes via the `verification` supervisor. Without that
 * supervisor the dispatch is dead: the row sits QUEUED forever, `isDue()` keeps
 * refusing for that (server, kind), and the Recovery Score staleness cap pins
 * the product at 50.
 */
class RunVerificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * 1 attempt, matching the `verification` supervisor: adoption is
     * fail-closed and not idempotent, so a retry would only find the row
     * already terminal and throw on the adoption guard.
     */
    public int $tries = 1;

    /** Wall-clock ceiling; matches the `verification` Horizon supervisor. */
    public int $timeout = 7200;

    public function __construct(
        public int $verificationRunId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('verification');
    }

    public function handle(
        RestoreTestRunner $restoreTestRunner,
        RecoveryScoreCalculator $calculator,
        StaleInFlightVerificationReaper $reaper,
        AuditLogger $audit,
    ): void {
        $verificationRun = VerificationRun::findOrFail($this->verificationRunId);
        $server = $verificationRun->server;
        $kind = $verificationRun->kind;

        // Only RESTORE_TEST has a runner. `verification-model.md` §1 keeps the
        // cheap integrity check ("does the backup survive a checksum pass")
        // separate from the expensive scratch restore, so an INTEGRITY row must
        // NOT be driven through RestoreTestRunner — that would burn a full
        // snapshot restore per tick and write restore-test results into a row
        // labelled integrity. Terminalize it instead, so `isDue()` is not
        // self-blocked by a row nothing can ever execute.
        if ($kind !== VerificationRunKind::RESTORE_TEST) {
            $this->terminalizeUnsupportedKind($verificationRun);

            return;
        }

        // Reap orphaned QUEUED/RUNNING runs for this (server, kind) BEFORE the
        // adoption guard — a stranded row would otherwise refuse the very run
        // that could clear it.
        $reaper->reap($server, $kind);

        // Adopt the QUEUED row: flip to RUNNING with started_at. Fails closed
        // on a row that isn't actually a QUEUED row.
        if ($verificationRun->status !== VerificationRunStatus::QUEUED) {
            throw new \InvalidArgumentException(
                "Verification run {$verificationRun->getKey()} is not QUEUED (status: {$verificationRun->status->value}) — refusing to adopt it"
            );
        }

        // Race guard: catch unique violation from the partial unique index.
        // If a concurrent job already flipped another row to RUNNING for this
        // (server, kind), the index blocks our UPDATE — surface the same
        // "already in flight" path the application-level guard takes.
        try {
            $verificationRun->update([
                'status' => VerificationRunStatus::RUNNING,
                'started_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('RunVerificationJob skipped: verification run already in progress (race)', [
                'verification_run_id' => $verificationRun->getKey(),
                'server_id' => $server->getKey(),
                'kind' => $kind->value,
            ]);

            return;
        }

        try {
            $restoreTestRunner->run($verificationRun);

            // Refresh Recovery Score after the run finishes
            $calculator->calculate($server);
        } catch (\Throwable $e) {
            // Single failure-handling path:
            // - We always have a handed-off row (verificationRunId is required).
            //   Re-read it fresh with NO status filter. The runner may have already
            //   flipped it to FAILED (keep its error tail) or it may
            //   have adopted it (started_at set) and then threw (flip, write tail).
            //   If the row is still QUEUED with started_at=null, the throw was a
            //   pre-adoption guard (one-in-flight) — do not mark FAILED.
            //   If the runner completed (PASSED) but score calculation threw,
            //   mark the run FAILED because the overall verification job failed.
            $freshRun = VerificationRun::whereKey($verificationRun->getKey())->first();

            if ($freshRun !== null) {
                if ($freshRun->status === VerificationRunStatus::FAILED) {
                    // Runner already flipped it — keep its error tail.
                } elseif ($freshRun->status === VerificationRunStatus::RUNNING) {
                    // Runner adopted it (flipped to RUNNING, set started_at) then threw.
                    // Flip to FAILED, write error tail.
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                } elseif ($freshRun->status === VerificationRunStatus::QUEUED && $freshRun->started_at !== null) {
                    // Runner adopted it but something went wrong before status flip.
                    // Treat same as RUNNING.
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                } elseif ($freshRun->status === VerificationRunStatus::PASSED) {
                    // Runner completed successfully but score calculation threw.
                    // The overall verification job failed, so mark the run FAILED.
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                }
                // If QUEUED with started_at=null: pre-adoption guard throw (one-in-flight).
                // Do not mark FAILED — the run was blocked, not failed.
            }

            Log::error('Verification run failed', [
                'verification_run_id' => $verificationRun->getKey(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Terminalize a run whose kind has no runner yet.
     *
     * Terminal rather than left QUEUED on purpose: `VerificationCadence::isDue()`
     * refuses while any QUEUED/RUNNING row exists for the (server, kind) pair, so
     * a row nothing can execute would self-block that cadence forever. FAILED is
     * also what the cadence treats as retryable — the next tick creates a fresh
     * row, so the capability gap shows up in the run history instead of silently
     * freezing the plan. No audit row: this is a capability gap in the engine,
     * not an outcome this job attempted.
     */
    private function terminalizeUnsupportedKind(VerificationRun $run): void
    {
        $kind = $run->kind;

        $run->update([
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now(),
            'results' => [
                'error' => "no {$kind->value} runner is implemented yet — row retained as a record only",
            ],
        ]);

        Log::warning('RunVerificationJob: unsupported verification kind', [
            'verification_run_id' => $run->getKey(),
            'kind' => $kind->value,
        ]);
    }

    private function recordFailureAudit(AuditLogger $audit, VerificationRun $run, Server $server, \Throwable $e): void
    {
        $audit->record(
            AuditAction::VERIFICATION_RUN,
            AuditResult::FAILURE,
            VerificationRun::class,
            $run->getKey(),
            "Verification run #{$run->getKey()} for {$server->name}",
            [
                'verification_run_id' => $run->getKey(),
                'server_id' => $server->getKey(),
                'error' => $e->getMessage(),
            ],
            $server->user_id,
        );
    }
}
