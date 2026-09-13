<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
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

    public function handle(RestoreTestRunner $runner, RecoveryScoreCalculator $calculator): void
    {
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

            Log::error('RunVerificationNowJob failed', [
                'server_id' => $server->getKey(),
                'run_id' => $run->getKey(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
