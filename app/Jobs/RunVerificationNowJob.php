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
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * On-demand verified restore test + RecoveryScore refresh.
 *
 * Runs the expensive scratch-restore path off the request cycle and refreshes
 * the Recovery Score when it finishes. Concurrency-guarded: no-op when a
 * RESTORE_TEST run is already QUEUED or RUNNING for the server.
 *
 * Auditing: the safety net in the catch writes a status row like any other, so
 * it writes an audit row too — without it a run that fails after
 * RestoreTestRunner recorded its own outcome would end FAILED with an audit
 * trail that still claims the runner's result. The runner is the authority on
 * the restore test's own outcome; this job only claims the FAILED status it
 * writes itself, and both rows carry the same run id so the trail reads as the
 * sequence it was.
 */
class RunVerificationNowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $serverId,
    ) {
        $this->onConnection('redis-long');
        $this->onQueue('verification');
    }

    public function handle(
        RestoreTestRunner $runner,
        RecoveryScoreCalculator $calculator,
        AuditLogger $audit,
    ): void {
        $server = Server::findOrFail($this->serverId);

        // Concurrency guard: no-op when a RESTORE_TEST run is already QUEUED or RUNNING
        $inFlightRun = VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->whereIn('status', [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING])
            ->first();

        if ($inFlightRun !== null) {
            Log::warning('RunVerificationNowJob skipped: restore test already in progress', [
                'server_id' => $server->getKey(),
                'existing_run_id' => $inFlightRun->getKey(),
                'existing_status' => $inFlightRun->status->value,
            ]);

            return;
        }

        // Create QUEUED RESTORE_TEST run
        $run = VerificationRun::create([
            'server_id' => $server->getKey(),
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        // Flip QUEUED → RUNNING with started_at
        $run->update([
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now(),
        ]);

        try {
            // Run the verified restore test (runner owns PASSED/FAILED + rto_seconds + results)
            $runner->run($run);

            // Refresh Recovery Score after the run finishes
            $calculator->calculate($server);
        } catch (\Throwable $e) {
            // Safety net: ensure run is never left RUNNING after a throwable
            $run->fresh()->update([
                'status' => VerificationRunStatus::FAILED,
                'completed_at' => now(),
            ]);

            // Audit the outcome next to the status write that produced it. The
            // message is stored raw, like RestoreTestRunner's catch: anything
            // command-shaped is already masked at the CommandRedactor seam.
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

            Log::error('RunVerificationNowJob failed', [
                'server_id' => $server->getKey(),
                'run_id' => $run->getKey(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
