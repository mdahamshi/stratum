<?php

namespace App\Services\Verification;

use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Owns verification run state transitions so jobs delegate model updates
 * instead of writing them inline.  Guarantees identical status values,
 * timestamps, failure-classification branches, and race-guard behaviour.
 */
class VerificationRunLifecycle
{
    public function __construct(protected ExecutionAlerts $alerts = new ExecutionAlerts) {}

    /**
     * Adopt a QUEUED run: flip to RUNNING with started_at.
     *
     * Returns true when adoption succeeded, false when a concurrent job
     * already flipped another row to RUNNING for this (server, kind) —
     * the race guard catches the UniqueConstraintViolationException and
     * surfaces the same "already in flight" path the application-level
     * guard takes.
     *
     * Throws InvalidArgumentException if the run is not in QUEUED status,
     * matching the guard the application-level job previously enforced.
     */
    public function adopt(VerificationRun $run): bool
    {
        if ($run->status !== VerificationRunStatus::QUEUED) {
            throw new \InvalidArgumentException(
                "Verification run {$run->getKey()} is not QUEUED (status: {$run->status->value}) — refusing to adopt it"
            );
        }

        try {
            $run->update([
                'status' => VerificationRunStatus::RUNNING,
                'started_at' => now(),
            ]);

            return true;
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('Verification run already in progress (race)', [
                'verification_run_id' => $run->getKey(),
                'server_id' => $run->server->getKey(),
                'kind' => $run->kind->value,
            ]);

            return false;
        }
    }

    /**
     * Terminalize a run whose kind has no runner implemented.
     *
     * Terminal rather than left QUEUED on purpose: `VerificationCadence::isDue()`
     * refuses while any QUEUED/RUNNING row exists for the (server, kind) pair, so
     * a row nothing can execute would self-block that cadence forever. A terminal
     * run of any outcome — PASSED or FAILED — inside the cadence window
     * suppresses the next tick for that kind, so this FAILED row also holds the
     * cadence for its interval instead of being re-read every tick. After the
     * window elapses the next tick creates a fresh row, so the capability gap
     * shows up in the run history instead of silently freezing the plan. No audit
     * row: this is a capability gap in the engine, not an outcome this job
     * attempted.
     *
     * As of task-158, INTEGRITY has a dedicated runner (IntegrityRunner). This
     * method remains for genuinely unsupported kinds (e.g., future kinds added
     * to the enum without a corresponding runner implementation).
     */
    public function terminalizeUnsupportedKind(VerificationRun $run): void
    {
        $kind = $run->kind;

        $run->update([
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now(),
            'results' => [
                'error' => "no {$kind->value} runner is implemented — row retained as a record only",
            ],
        ]);

        Log::warning('Verification run: unsupported verification kind', [
            'verification_run_id' => $run->getKey(),
            'kind' => $kind->value,
        ]);
    }

    /**
     * Handle a failure after the runner has thrown.
     *
     * Re-reads the run fresh and applies the same multi-branch classification
     * that RunVerificationJob previously wrote inline:
     *   - FAILED already: keep its error tail (no-op)
     *   - RUNNING: flip to FAILED, write error tail
     *   - QUEUED with started_at set: flip to FAILED, write error tail
     *   - PASSED: flip to FAILED (job itself failed, e.g. score calc threw)
     *   - QUEUED with started_at=null: pre-adoption guard throw — do NOT mark FAILED
     *
     * Always logs the error via Log::error (same as the original inline path).
     * When the run ends (or remains) FAILED, emits a VERIFICATION_FAILED alert
     * (dedup-keyed per verification run row) carrying the observed error. The
     * emit is guarded so the path that merely re-reads an already-FAILED run
     * never duplicates an alert.
     */
    public function handleFailure(
        VerificationRun $run,
        \Throwable $e,
        Server $server,
        AuditLogger $audit,
    ): void {
        $freshRun = VerificationRun::whereKey($run->getKey())->first();

        if ($freshRun !== null) {
            if ($freshRun->status !== VerificationRunStatus::FAILED) {
                $errorMessage = $e->getMessage();
                $results = array_merge($freshRun->results ?? [], ['error' => $errorMessage]);

                if ($freshRun->status === VerificationRunStatus::RUNNING) {
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                        'results' => $results,
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                } elseif ($freshRun->status === VerificationRunStatus::QUEUED && $freshRun->started_at !== null) {
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                        'results' => $results,
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                } elseif ($freshRun->status === VerificationRunStatus::PASSED) {
                    $freshRun->update([
                        'status' => VerificationRunStatus::FAILED,
                        'completed_at' => now(),
                        'results' => $results,
                    ]);
                    $this->recordFailureAudit($audit, $freshRun, $server, $e);
                }
                // If QUEUED with started_at=null: pre-adoption guard throw —
                // do not mark FAILED (fall through to below log)
            }
            // if ($freshRun->status === VerificationRunStatus::FAILED): keep error tail, no-op
        }

        // Emit a VERIFICATION_FAILED alert only if the run ended in FAILED. Re-read
        // fresh to detect a no-op branch (already FAILED) and to ensure we never
        // emit when the pre-adoption guard path applies.
        $observed = VerificationRun::whereKey($run->getKey())->first();
        if ($observed !== null && $observed->status === VerificationRunStatus::FAILED) {
            $this->alerts->failure(AlertType::VERIFICATION_FAILED, $observed, 'Verification failed', [
                'error' => $e->getMessage(),
            ]);
        }

        Log::error('Verification run failed', [
            'verification_run_id' => $run->getKey(),
            'error' => $e->getMessage(),
        ]);
    }

    private function recordFailureAudit(
        AuditLogger $audit,
        VerificationRun $run,
        Server $server,
        \Throwable $e,
    ): void {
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
