<?php

namespace App\Jobs;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\User;
use App\Notifications\BackupPlanSkippedNotification;
use App\Services\Backup\StaleInFlightBackupReaper;
use App\Support\CronSchedule;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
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

        // Newest finalized plan per server only (P1-8). A superseded plan can
        // still carry schedule_enabled=true (built before the builder started
        // disabling the plan it supersedes) — dispatching it would run nightly
        // restic jobs against a staler plan set alongside the current one.
        // Tie-break on id desc: rebuilds inside one second share a generated_at.
        $plans = $plans
            ->groupBy('server_id')
            ->map(fn ($serverPlans) => $serverPlans
                ->sort(function (BackupPlan $a, BackupPlan $b): int {
                    $byGenerated = $b->generated_at <=> $a->generated_at;

                    return $byGenerated !== 0 ? $byGenerated : ($b->id <=> $a->id);
                })
                ->first());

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

        // Once-per-day guard, two arms (see docs/backup-model.md §3.1):
        // 1. a run that already started today — COMPLETED or RUNNING. RUNNING counts
        //    because the cron due-gate stays "due" for the rest of the calendar day, so
        //    without it the next tick mid-run writes a phantom QUEUED row that D6's
        //    one-in-flight guard refuses — and that phantom then blocks every remaining
        //    tick of the day, unreapable (the reaper runs at the runBackupNow
        //    dispatch site and inside BackupRunner::run — this tick reaches neither).
        // 2. a QUEUED row created today — prevents double-dispatch while it waits.
        //
        // FAILED deliberately does not block: the next tick retries it, so a day's
        // successful backup is what makes the plan protected and a transient failure
        // cannot leave it unprotected for 24h.
        //
        // started_at/created_at are UTC-stored; day window is in plan timezone.
        // Convert window boundaries to UTC for DB comparison (see docs/backup-model.md §3.1).
        $windowStart = $now->copy()->startOfDay()->setTimezone('UTC');
        $windowEnd = $now->copy()->endOfDay()->setTimezone('UTC');

        $runStartedOrQueuedToday = Backup::query()
            ->where('plan_id', $plan->id)
            ->where(function ($q) use ($windowStart, $windowEnd) {
                $q->where(function ($q2) use ($windowStart, $windowEnd) {
                    $q2->whereIn('status', [BackupStatus::RUNNING, BackupStatus::COMPLETED])
                        ->where('started_at', '>=', $windowStart)
                        ->where('started_at', '<=', $windowEnd);
                })->orWhere(function ($q2) use ($windowStart, $windowEnd) {
                    $q2->where('status', BackupStatus::QUEUED)
                        ->where('created_at', '>=', $windowStart)
                        ->where('created_at', '<=', $windowEnd);
                });
            })
            ->exists();

        if ($runStartedOrQueuedToday) {
            return; // A run already started today, or a QUEUED row is waiting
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

        // Orphan reaper BEFORE the guarded create (D6): a stranded in-flight row
        // for this pair (a QUEUED row no worker ever picked up, or a RUNNING row
        // whose worker died) can no longer be healed by BackupRunner's own reaper —
        // the partial unique index rejects the new QUEUED row before the runner is
        // ever reached — and without this reap it would silently block this plan's
        // schedule forever (every tick catches the violation and skips).
        app(StaleInFlightBackupReaper::class)->reap($server, $destination);

        // Create QUEUED row (GF-25c shape) and pass its id to RunBackupPlanJob.
        // Catch unique violation from the partial unique index — if a concurrent
        // request already created a QUEUED/RUNNING row, silently no-op (same as
        // the application-level guard in BackupRunner).
        try {
            $queued = Backup::create([
                'server_id' => $server->id,
                'plan_id' => $plan->id,
                'destination_id' => $destination->id,
                'status' => BackupStatus::QUEUED,
                'started_at' => null,
                'completed_at' => null,
                'manifest' => null,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Log::info('CreateBackupJob: skipped - backup already in flight', [
                'plan_id' => $plan->id,
                'destination_id' => $destination->id,
                'server_id' => $server->id,
            ]);

            return;
        }

        // Dispatch the backup job with the QUEUED row identity
        RunBackupPlanJob::dispatch($plan->id, $destination->id, $queued->id);

        Log::info('CreateBackupJob: dispatched RunBackupPlanJob', [
            'plan_id' => $plan->id,
            'destination_id' => $destination->id,
            'server_id' => $server->id,
            'backup_id' => $queued->id,
        ]);
    }
}
