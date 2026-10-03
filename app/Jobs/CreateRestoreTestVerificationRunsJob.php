<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationCadence;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that finds due backup plans and creates restore test verification runs.
 *
 * Runs daily at 04:00 via Laravel Scheduler. Self-gates on:
 * - plan.verification_enabled
 * - plan.finalized_at set && blocked_reason null
 * - no in-flight run for that server + RESTORE_TEST kind
 * - no completed PASSED run within the plan's restore test interval
 *
 * Each created QUEUED row is dispatched to RunVerificationJob, the single entry
 * point that executes a verification run — see docs/adr/0001 for the
 * create-QUEUED-before-dispatch pattern.
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 */
class CreateRestoreTestVerificationRunsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Trigger-only job; the real work runs on RunVerificationJob's ceiling. */
    public int $timeout = 60;

    /** One attempt: creating rows and dispatching is not worth re-running. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {}

    public function handle(VerificationCadence $cadence, StaleInFlightVerificationReaper $reaper): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CreateRestoreTestVerificationRunsJob: no users found, skipping');

            return;
        }

        foreach ($userIds as $userId) {
            $this->processUser($cadence, $reaper, (int) $userId);
        }
    }

    /**
     * @return list<int>
     */
    private function resolveUserIds(): array
    {
        if ($this->userId !== null) {
            return [$this->userId];
        }

        return array_values(User::query()->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    private function processUser(VerificationCadence $cadence, StaleInFlightVerificationReaper $reaper, int $userId): void
    {
        $this->reapStaleRuns($reaper, $userId, VerificationRunKind::RESTORE_TEST);

        $duePlans = $cadence->duePlans(VerificationRunKind::RESTORE_TEST);

        $count = 0;
        foreach ($duePlans as $plan) {
            // Verify the plan belongs to this user (via server)
            if ($plan->server->user_id !== $userId) {
                continue;
            }

            // Create QUEUED run. Catch unique violation from the partial unique
            // index — if a concurrent job already created a QUEUED/RUNNING row
            // for this (server, kind), skip this plan (same as the cadence guard).
            try {
                $run = VerificationRun::create([
                    'server_id' => $plan->server_id,
                    'kind' => VerificationRunKind::RESTORE_TEST,
                    'status' => VerificationRunStatus::QUEUED,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                Log::info('CreateRestoreTestVerificationRunsJob: skipped - run already in flight', [
                    'plan_id' => $plan->id,
                    'server_id' => $plan->server_id,
                ]);

                continue;
            }

            RunVerificationJob::dispatch($run->id);

            $count++;

            Log::info('CreateRestoreTestVerificationRunsJob: created restore test verification run', [
                'plan_id' => $plan->id,
                'server_id' => $plan->server_id,
            ]);
        }

        if ($count === 0) {
            Log::info('CreateRestoreTestVerificationRunsJob: no due plans for restore test verification', [
                'user_id' => $userId,
            ]);
        } else {
            Log::info('CreateRestoreTestVerificationRunsJob: enqueued restore test verification runs', [
                'user_id' => $userId,
                'count' => $count,
            ]);
        }
    }

    /**
     * Force-fail stale in-flight rows for this user's servers before the cadence
     * gate reads them.
     *
     * `VerificationCadence::isDue()` refuses while any QUEUED/RUNNING row exists
     * for a (server, kind) pair, and that refusal happens out here — before
     * RunVerificationJob's own reaper would ever get a chance to clear a row
     * whose job was lost. A stranded row would self-block the cadence forever,
     * which is exactly the failure this job's own QUEUED rows used to cause.
     */
    private function reapStaleRuns(
        StaleInFlightVerificationReaper $reaper,
        int $userId,
        VerificationRunKind $kind,
    ): void {
        Server::query()
            ->where('user_id', $userId)
            ->each(fn (Server $server) => $reaper->reap($server, $kind));
    }
}
