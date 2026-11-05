<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Verification\IntegrityRunner;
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
     * 1 attempt, matching the `verification` supervisor: QUEUED is adopted, a
     * RUNNING retry now continues instead of throwing on the adoption guard,
     * and the single attempt still matches the supervisor.
     */
    public int $tries = 1;

    /** Wall-clock ceiling; matches the `verification` Horizon supervisor. */
    public int $timeout = 7800;

    public function __construct(
        public int $verificationRunId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('verification');
    }

    public function handle(
        RestoreTestRunner $restoreTestRunner,
        IntegrityRunner $integrityRunner,
        RecoveryScoreCalculator $calculator,
        StaleInFlightVerificationReaper $reaper,
        AuditLogger $audit,
        VerificationRunLifecycle $lifecycle,
    ): void {
        $verificationRun = VerificationRun::findOrFail($this->verificationRunId);
        $server = $verificationRun->server;
        $kind = $verificationRun->kind;

        // Reap orphaned QUEUED/RUNNING runs for this (server, kind) BEFORE the
        // adoption guard — a stranded row would otherwise refuse the very run
        // that could clear it.
        $reaper->reap($server, $kind);

        $verificationRun->refresh();

        // Branch on status: adopt QUEUED, continue RUNNING, return otherwise.
        if ($verificationRun->status === VerificationRunStatus::QUEUED) {
            $adopted = $lifecycle->adopt($verificationRun);

            if (! $adopted) {
                return;
            }
        } elseif ($verificationRun->status === VerificationRunStatus::RUNNING) {
            // Continue without adopting.
        } else {
            return;
        }

        $verificationRun->refresh();
        $server = $verificationRun->server;
        $kind = $verificationRun->kind;

        try {
            if ($kind === VerificationRunKind::RESTORE_TEST) {
                try {
                    $restoreTestRunner->prepare($verificationRun);

                    // Reload the run; prepare may have failed it.
                    $verificationRun->refresh();

                    if ($verificationRun->status !== VerificationRunStatus::RUNNING) {
                        return;
                    }

                    $more = $restoreTestRunner->verifyNext($verificationRun);

                    $verificationRun->refresh();

                    if ($verificationRun->status !== VerificationRunStatus::RUNNING) {
                        return;
                    }

                    if ($more) {
                        dispatch(new RunVerificationJob($verificationRun->id));

                        return;
                    }

                    $restoreTestRunner->finalize($verificationRun);

                    // Refresh Recovery Score after the run finalizes.
                    $calculator->calculate($server);
                } finally {
                    $restoreTestRunner->disconnect($server);
                }
            } elseif ($kind === VerificationRunKind::INTEGRITY) {
                $integrityRunner->run($verificationRun);
            } else {
                $lifecycle->terminalizeUnsupportedKind($verificationRun);
            }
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
            $lifecycle->handleFailure($verificationRun, $e, $server, $audit);

            throw $e;
        }
    }
}
