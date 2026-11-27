<?php

namespace App\Services;

use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\User;
use App\Notifications\BackupPlanSkippedNotification;
use App\Notifications\BackupsPausedNotification;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\StaleInFlightBackupReaper;
use App\Support\CronSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DuePlanScheduler
{
    public function dispatchDuePlansForUser(int $userId, CarbonImmutable $now): void
    {
        $plansByServer = BackupPlan::query()
            ->whereHas('server', fn ($q) => $q->where('user_id', $userId))
            ->where('schedule_enabled', true)
            ->whereNotNull('schedule_cron')
            ->where('schedule_cron', '!=', '')
            ->with(['server', 'server.preferredBackupDestination'])
            ->get()
            ->groupBy('server_id');

        // Newest finalized plan per server (P1-8), then apply the schedule gates
        // to the winner. Selecting the newest first — rather than filtering
        // schedule_enabled in SQL and grouping after — is what stops a paused
        // newest plan from losing to a superseded enabled one (B2E-4). A
        // superseded plan can still carry schedule_enabled=true (built before the
        // builder started disabling the plan it supersedes); dispatching it would
        // run nightly restic jobs against a staler plan set alongside the current
        // one.
        foreach ($plansByServer as $serverPlans) {
            $server = $serverPlans->first()?->server;

            if ($server === null) {
                continue;
            }

            $plan = BackupPlan::latestFinalizedFor($server);

            // Review-pending pause: if the latest plan (by id) of any finalization
            // is still unfinalized but has scheduling enabled, scheduled backups are
            // paused — notify the user once per day.
            $latestAny = BackupPlan::query()
                ->where('server_id', $server->getKey())
                ->latest('id')
                ->first();

            if ($latestAny !== null
                && $latestAny->schedule_enabled
                && $latestAny->finalized_at === null) {
                $tz = CronSchedule::resolveTimezone($latestAny->schedule_timezone);
                $planNow = $now->copy()->setTimezone($tz);

                $user = User::find($userId);

                if ($user !== null) {
                    $cacheKey = sprintf('schedule-paused-notified:%d:%s', $server->getKey(), $planNow->toDateString());

                    if (Cache::add($cacheKey, true, $planNow->copy()->endOfDay())) {
                        $user->notify(new BackupsPausedNotification($latestAny, $server));
                    }
                }

                continue;
            }

            if ($plan === null
                || ! $plan->schedule_enabled
                || $plan->schedule_cron === '') {
                continue;
            }

            // Reuse the server (and its destination) already loaded with the
            // candidate plans instead of letting processPlan lazily re-query it.
            $plan->setRelation('server', $server);

            $this->processPlan($plan, $userId, $now);
        }
    }

    protected function processPlan(BackupPlan $plan, int $userId, CarbonImmutable $now): void
    {
        if (! CronSchedule::isValidTimezone($plan->schedule_timezone)) {
            Log::warning('CreateBackupJob: invalid schedule timezone', [
                'plan_id' => $plan->id,
                'timezone' => $plan->schedule_timezone,
            ]);

            return;
        }

        $tz = CronSchedule::resolveTimezone($plan->schedule_timezone);
        $planNow = $now->copy()->setTimezone($tz);

        // Check if cron is due
        $nextRun = CronSchedule::nextRun($plan->schedule_cron, $tz, $planNow->copy()->startOfDay());

        if ($nextRun === null) {
            Log::warning('CreateBackupJob: invalid cron expression', [
                'plan_id' => $plan->id,
                'cron' => $plan->schedule_cron,
            ]);

            return;
        }

        // Not due yet if the next scheduled run is still in the future
        if ($nextRun->gt($planNow)) {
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
        $windowStart = $planNow->copy()->startOfDay()->setTimezone('UTC');
        $windowEnd = $planNow->copy()->endOfDay()->setTimezone('UTC');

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
            $cacheKey = sprintf('schedule-skip-notified:%d:%s', $plan->id, $planNow->toDateString());
            if (Cache::add($cacheKey, true, $planNow->copy()->endOfDay())) {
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
        $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

        app(StaleInFlightBackupReaper::class)->reap($server, $repository);

        // Create QUEUED row (GF-25c shape) and pass its id to RunBackupPlanJob.
        // Catch unique violation from the partial unique index — if a concurrent
        // request already created a QUEUED/RUNNING row, silently no-op (same as
        // the application-level guard in BackupRunner).
        try {
            $queued = Backup::createQueuedRow($server, $plan, $repository, BackupTrigger::SCHEDULED, null);
        } catch (UniqueConstraintViolationException $e) {
            Log::info('CreateBackupJob: skipped - backup already in flight', [
                'plan_id' => $plan->id,
                'repository_id' => $repository->id,
                'server_id' => $server->id,
            ]);

            return;
        }

        // Dispatch the backup job with the QUEUED row identity
        RunBackupPlanJob::dispatch($plan->id, $destination->id, $queued->id);

        Log::info('CreateBackupJob: dispatched RunBackupPlanJob', [
            'plan_id' => $plan->id,
            'repository_id' => $repository->id,
            'server_id' => $server->id,
            'backup_id' => $queued->id,
        ]);
    }
}
