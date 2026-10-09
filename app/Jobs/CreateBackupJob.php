<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\DuePlanScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled job that finds due backup plans and dispatches RunBackupPlanJob for each.
 *
 * Runs every minute via Laravel Scheduler. Self-gates on:
 * - plan.schedule_enabled
 * - plan.schedule_cron is due (evaluated in the plan's timezone; the once-per-day
 *   guarantee comes from the guard in processPlan(), not from the cron check)
 * - plan.finalized_at set && blocked_reason null
 * - server.preferred_backup_destination_id is set
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 */
class CreateBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Trigger-only job; the real work runs on RunBackupPlanJob's ceiling. */
    public int $timeout = 60;

    /** One attempt: creating a row and dispatching is not worth re-running. */
    public int $tries = 1;

    public function __construct(
        public ?int $userId = null,
    ) {}

    public function handle(): void
    {
        $userIds = $this->resolveUserIds();

        if ($userIds === []) {
            Log::warning('CreateBackupJob: no users found, skipping');

            return;
        }

        $now = CarbonImmutable::now();
        $scheduler = app(DuePlanScheduler::class);

        foreach ($userIds as $userId) {
            $scheduler->dispatchDuePlansForUser($userId, $now);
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
}
