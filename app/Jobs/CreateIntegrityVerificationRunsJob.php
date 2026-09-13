<?php

namespace App\Jobs;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\VerificationCadence;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that finds due backup plans and creates integrity verification runs.
 *
 * Runs hourly via Laravel Scheduler. Self-gates on:
 * - plan.verification_enabled
 * - plan.finalized_at set && blocked_reason null
 * - no in-flight run for that server + INTEGRITY kind
 * - no completed PASSED run within the plan's integrity interval
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 */
class CreateIntegrityVerificationRunsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public ?int $userId = null,
    ) {}

    public function handle(VerificationCadence $cadence): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CreateIntegrityVerificationRunsJob: no users found, skipping');

            return;
        }

        foreach ($userIds as $userId) {
            $this->processUser($cadence, (int) $userId);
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

    private function processUser(VerificationCadence $cadence, int $userId): void
    {
        $duePlans = $cadence->duePlans(VerificationRunKind::INTEGRITY);

        $count = 0;
        foreach ($duePlans as $plan) {
            // Verify the plan belongs to this user (via server)
            if ($plan->server->user_id !== $userId) {
                continue;
            }

            VerificationRun::create([
                'server_id' => $plan->server_id,
                'kind' => VerificationRunKind::INTEGRITY,
                'status' => VerificationRunStatus::QUEUED,
            ]);

            $count++;

            Log::info('CreateIntegrityVerificationRunsJob: created integrity verification run', [
                'plan_id' => $plan->id,
                'server_id' => $plan->server_id,
            ]);
        }

        if ($count === 0) {
            Log::info('CreateIntegrityVerificationRunsJob: no due plans for integrity verification', [
                'user_id' => $userId,
            ]);
        } else {
            Log::info('CreateIntegrityVerificationRunsJob: enqueued integrity verification runs', [
                'user_id' => $userId,
                'count' => $count,
            ]);
        }
    }
}
