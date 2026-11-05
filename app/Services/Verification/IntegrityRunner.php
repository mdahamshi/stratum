<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\VerificationRunStatus;
use App\Models\VerificationRun;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticCheckResult;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;

/**
 * Orchestrator for the INTEGRITY verification kind.
 *
 * Runs `restic check --read-data` (full read, no subset — the cheap "does the
 * backup survive a checksum pass" arm of verification-model.md §1, kept separate
 * from the expensive scratch restore) against the latest completed backup's
 * repository and records the structured result on the VerificationRun row.
 *
 * Mirrors the shipped RestoreTestRunner prepare()/verifyNext()/finalize() path:
 * run() accepts an existing RUNNING row (the caller adopted the QUEUED row via
 * VerificationRunLifecycle::adopt()). The row IS the result — this runner owns
 * PASSED/FAILED + completed_at + results.
 *
 * Failure handling is split by class:
 *   - A legitimate failed repository check is a RESULT, not an error: the wrapper
 *     returns a ResticCheckResult with passed=false, which maps to a FAILED run
 *     carrying the structured packs_missing payload.
 *   - An operator failure (container launch failed, poll timed out) is a THROW.
 *     This runner does NOT catch it and does NOT write a second failure record —
 *     it propagates to RunVerificationJob, whose existing lifecycle failure path
 *     (VerificationRunLifecycle::handleFailure) owns the FAILED write and the
 *     error tail.
 *
 * Results payload shape:
 *   - passed: bool
 *   - checked_at: ISO timestamp
 *   - errors: int
 *   - packs_missing: list<string>
 *   - sample_errors: list<string>  Bounded, scrubbed tail of matched error lines
 *   - summary: short restic summary/tail
 */
class IntegrityRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
        protected RecoveryScoreCalculator $scoreCalculator,
        protected AuditLogger $audit,
        protected ExecutionAlerts $alerts = new ExecutionAlerts,
    ) {}

    /**
     * Run the integrity check on an existing RUNNING row.
     *
     * @throws \Throwable Propagated operator failures (wrapper launch/timeout);
     *                    RunVerificationJob's lifecycle failure path records them.
     */
    public function run(VerificationRun $run): void
    {
        $server = $run->server;

        $run->update([
            'started_at' => now(),
        ]);

        // Same backup selection as RestoreTestRunner: latest COMPLETED backup
        // with a snapshot_id, nulls-last on completed_at.
        $backup = $this->scoreCalculator->latestCompletedBackup($server, true);

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');
            $this->executor->disconnect($server);

            return;
        }

        try {
            // Load destination credentials exactly as RestoreTestRunner does.
            $env = $this->resticRepository->build($backup->repository)['env'];

            // Full --read-data check: no subset percent, so every pack is read.
            $result = $this->resticWrapper->check($server, $env);

            $passed = $result->passed;
            $packsMissing = $result->damagedTokenIds();

            $run->update([
                'status' => $passed ? VerificationRunStatus::PASSED : VerificationRunStatus::FAILED,
                'completed_at' => now(),
                'results' => [
                    'passed' => $passed,
                    'checked_at' => now()->toIso8601String(),
                    'errors' => $result->errorsCount,
                    'packs_missing' => $packsMissing,
                    'sample_errors' => $result->sampleErrorLines,
                    'summary' => $this->buildSummary($result),
                ],
            ]);

            // Audit the outcome next to the status write that produced it.
            $this->audit->record(
                AuditAction::VERIFICATION_RUN,
                $passed ? AuditResult::SUCCESS : AuditResult::FAILURE,
                VerificationRun::class,
                $run->getKey(),
                "Verification run #{$run->getKey()} for {$server->name}",
                [
                    'verification_run_id' => $run->getKey(),
                    'server_id' => $server->getKey(),
                    'passed' => $passed,
                    'errors' => $result->errorsCount,
                    'packs_missing_count' => count($packsMissing),
                ],
                $server->user_id,
            );

            if (! $passed) {
                $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
                    'passed' => false,
                    'errors' => $result->errorsCount,
                    'packs_missing_count' => count($packsMissing),
                ]);
            }
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * Set the run to FAILED with a structured payload (no restic check ran).
     *
     * @param  array<string, mixed>  $detail  Extra result entries merged alongside the message.
     */
    private function fail(VerificationRun $run, string $message, array $detail = []): void
    {
        $run->update([
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now(),
            'results' => array_merge([
                'passed' => false,
                'checked_at' => now()->toIso8601String(),
                'errors' => 0,
                'packs_missing' => [],
                'sample_errors' => [],
                'summary' => $message,
            ], $detail),
        ]);

        $server = $run->server;

        $this->audit->record(
            AuditAction::VERIFICATION_RUN,
            AuditResult::FAILURE,
            VerificationRun::class,
            $run->getKey(),
            "Verification run #{$run->getKey()} for {$server->name}",
            [
                'verification_run_id' => $run->getKey(),
                'server_id' => $server->getKey(),
                'error' => $message,
            ],
            $server->user_id,
        );

        $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
            'error' => $message,
        ]);
    }

    /**
     * Build a short summary string from the check result.
     */
    private function buildSummary(ResticCheckResult $result): string
    {
        if ($result->passed) {
            return 'Repository check passed: no errors found';
        }

        $packs = $result->damagedTokenIds();
        $first = $packs[0] ?? 'unknown';

        return "Repository check failed: {$result->errorsCount} error(s), ".count($packs)." damaged pack(s) (first: {$first})";
    }
}
