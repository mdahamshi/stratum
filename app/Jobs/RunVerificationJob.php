<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationRunLifecycle;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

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

    protected VerificationRunLifecycle $lifecycle;

    public function __construct(
        public int $verificationRunId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('verification');
        $this->lifecycle = app(VerificationRunLifecycle::class);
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
            $this->lifecycle->terminalizeUnsupportedKind($verificationRun);

            return;
        }

        // Reap orphaned QUEUED/RUNNING runs for this (server, kind) BEFORE the
        // adoption guard — a stranded row would otherwise refuse the very run
        // that could clear it.
        $reaper->reap($server, $kind);

        // Adopt the QUEUED row: flip to RUNNING with started_at.
        // Fails closed on a row that isn't actually a QUEUED row; the lifecycle
        // adopt() enforces the QUEUED guard and race-guards the unique index.
        $adopted = $this->lifecycle->adopt($verificationRun);

        if (! $adopted) {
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
            // Single failure-handling path — delegate all status-transition logic
            // to the lifecycle module so jobs don't duplicate the runner's semantics.
            $this->lifecycle->handleFailure($verificationRun, $e, $server, $audit);

            throw $e;
        }
    }
}
