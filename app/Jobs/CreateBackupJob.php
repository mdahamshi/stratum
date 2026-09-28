<?php

namespace App\Jobs;

use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\User;
use App\Notifications\BackupPlanSkippedNotification;
use App\Support\CronSchedule;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Scheduled job that finds due backup plans and dispatches RunBackupPlanJob for each.
 *
 * Runs every minute via Laravel Scheduler. Self-gates on:
 * - plan.schedule_enabled
 * - plan.schedule_cron is due (once per calendar day per plan, in the plan's timezone)
 * - plan.finalized_at set && blocked_reason null
 * - server.preferred_backup_destination_id is set
 *
 * There is no authenticated user in the scheduler/CLI context, so when no
 * explicit $userId is given the job iterates all users (empty set → skip).
 */
class CreateBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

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

        foreach ($userIds as $userId) {
            $this->processUser((int) $userId);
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

    private function processUser(int $userId): void
    {
        $plans = BackupPlan::query()
            ->whereHas('server', fn ($q) => $q->where('user_id', $userId))
            ->where('schedule_enabled', true)
            ->whereNotNull('finalized_at')
            ->whereNull('blocked_reason')
            ->whereNotNull('schedule_cron')
            ->where('schedule_cron', '!=', '')
            ->with(['server', 'server.preferredBackupDestination'])
            ->get();

        foreach ($plans as $plan) {
            $this->processPlan($plan, $userId);
        }
    }

    private function processPlan(BackupPlan $plan, int $userId): void
    {
        $tz = $plan->schedule_timezone ?? config('app.timezone', 'UTC');
        $now = Carbon::now($tz);

        // Check if cron is due
        $nextRun = CronSchedule::nextRun($plan->schedule_cron, $tz, $now->copy()->startOfDay());

        if ($nextRun === null) {
            Log::warning('CreateBackupJob: invalid cron expression', [
                'plan_id' => $plan->id,
                'cron' => $plan->schedule_cron,
            ]);

            return;
        }

        // Not due yet if the next scheduled run is still in the future
        if ($nextRun->gt($now)) {
            return;
        }

        // Check if we already ran this plan in the plan's current calendar day
        $alreadyRanToday = Backup::query()
            ->where('plan_id', $plan->id)
            ->where('started_at', '>=', $now->copy()->startOfDay())
            ->where('started_at', '<=', $now->copy()->endOfDay())
            ->exists();

        if ($alreadyRanToday) {
            return; // Already ran today
        }

        $server = $plan->server;

        if (! $server) {
            Log::warning('CreateBackupJob: plan has no server', ['plan_id' => $plan->id]);

            return;
        }

        // Use the new predicate to check for resolvable preferred destination
        $user = User::find($userId);

        if (! $user) {
            Log::warning('CreateBackupJob: user no longer exists, skipping plan', [
                'plan_id' => $plan->id,
                'server_id' => $server->id,
                'user_id' => $userId,
            ]);

            return;
        }

        $destination = $server->resolvablePreferredDestination($user);

        if (! $destination) {
            // Check if we've already sent a notification for this plan today
            $cacheKey = sprintf('schedule-skip-notified:%d:%s', $plan->id, $now->toDateString());
            if (Cache::add($cacheKey, true, $now->copy()->endOfDay())) {
                // Send notification only if we successfully set the cache (first writer wins)
                $user->notify(new BackupPlanSkippedNotification($plan, $server));
            }

            Log::info('CreateBackupJob: skipping plan - no resolvable preferred destination', [
                'plan_id' => $plan->id,
                'server_id' => $server->id,
                'user_id' => $userId,
            ]);

            return;
        }

        // Dispatch the backup job
        RunBackupPlanJob::dispatch($plan->id, $destination->id);

        Log::info('CreateBackupJob: dispatched RunBackupPlanJob', [
            'plan_id' => $plan->id,
            'destination_id' => $destination->id,
            'server_id' => $server->id,
        ]);
    }
}
