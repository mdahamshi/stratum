<?php

use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Jobs\CreateBackupJob;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Notifications\BackupPlanSkippedNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Feature tests for CreateBackupJob (scheduled dispatch of RunBackupPlanJob).
 *
 * Time is pinned with Carbon::setTestNow so cron due-gating is deterministic.
 */
beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));
    $this->user = User::factory()->create();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function dueBackupSetup(array $overrides = []): array
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);
    $plan = BackupPlan::factory()->create(array_merge([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => null,
    ], $overrides));

    return compact('user', 'server', 'destination', 'plan');
}

it('dispatches RunBackupPlanJob for a due finalized enabled plan', function (): void {
    Queue::fake();
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup();

    (new CreateBackupJob($user->id))->handle();

    Queue::assertPushed(RunBackupPlanJob::class, function (RunBackupPlanJob $job) use ($plan, $destination): bool {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });

    $backup = Backup::where('plan_id', $plan->id)->first();
    expect($backup)->not->toBeNull()
        ->and($backup->trigger?->value ?? $backup->trigger)->toBe(BackupTrigger::SCHEDULED->value)
        ->and($backup->triggered_by)->toBeNull()
        ->and($backup->repository_id)->not->toBeNull();
});

it('does not dispatch when plan is not finalized', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['finalized_at' => null]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('does not dispatch when plan is blocked', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['blocked_reason' => 'UNKNOWN paths pending classification']);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('does not dispatch when schedule is disabled', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['schedule_enabled' => false]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('dispatches only the newest plan when one server has two eligible plans', function (): void {
    Queue::fake();
    ['user' => $user, 'plan' => $olderPlan, 'destination' => $destination] = dueBackupSetup([
        'generated_at' => now()->subDay(),
    ]);

    // The older plan is still schedule_enabled — the shape left behind by plans
    // built before BackupPlanBuilder started disabling the plan it supersedes.
    // Both plans pass every gate and the once-per-day guard is keyed per plan_id,
    // so without a newest-per-server filter both would dispatch.
    $newerPlan = BackupPlan::factory()->create([
        'server_id' => $olderPlan->server_id,
        'previous_plan_id' => $olderPlan->id,
        'generated_at' => now()->subHour(),
        'finalized_at' => now()->subHour(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertPushed(RunBackupPlanJob::class, 1);
    Queue::assertPushed(RunBackupPlanJob::class, fn (RunBackupPlanJob $job): bool => $job->planId === $newerPlan->id);
});

it('breaks a generated_at tie on the newest plan id', function (): void {
    Queue::fake();
    $generatedAt = now()->subDay();
    ['user' => $user, 'plan' => $firstPlan] = dueBackupSetup([
        'generated_at' => $generatedAt,
    ]);

    // Two rebuilds inside one second share a generated_at (the builder stamps
    // now()), so the per-server selection needs the id tie-break to be stable.
    $secondPlan = BackupPlan::factory()->create([
        'server_id' => $firstPlan->server_id,
        'previous_plan_id' => $firstPlan->id,
        'generated_at' => $generatedAt,
        'finalized_at' => now()->subHour(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertPushed(RunBackupPlanJob::class, 1);
    Queue::assertPushed(RunBackupPlanJob::class, fn (RunBackupPlanJob $job): bool => $job->planId === $secondPlan->id);
});

it('does not dispatch when cron is not due yet today', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['schedule_cron' => '0 23 * * *']); // 23:00, now is 05:00

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('does not dispatch when server has no preferred destination', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('does not dispatch twice on the same calendar day', function (): void {
    Queue::fake();
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup();

    // An earlier run today already exists (cron is 02:00; one run happened at 03:00).
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($plan->server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::create(2026, 9, 11, 3, 0, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('does not dispatch while a run started today is still RUNNING', function (): void {
    Queue::fake();
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup();

    // The 02:00 run is still in flight (picked up at 02:05, no completed_at yet). An
    // in-flight row must block re-dispatch: the next tick would otherwise leave a
    // phantom QUEUED row that the runner's one-in-flight guard (D6) refuses and that
    // then blocks every remaining tick of the day.
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($plan->server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => Carbon::create(2026, 9, 11, 2, 5, 0, 'UTC'),
        'completed_at' => null,
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
    expect(Backup::query()->count())->toBe(1); // no phantom QUEUED row was written
});

it('retries today when this morning\'s run FAILED', function (): void {
    Queue::fake();
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup();

    // A transient failure must not leave the plan unprotected for the next 24h:
    // the next scheduler tick today dispatches again.
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($plan->server, $destination)->id,
        'status' => BackupStatus::FAILED,
        'started_at' => Carbon::create(2026, 9, 11, 3, 0, 0, 'UTC'),
        'completed_at' => Carbon::create(2026, 9, 11, 3, 5, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertPushed(RunBackupPlanJob::class, function (RunBackupPlanJob $job) use ($plan, $destination): bool {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });
});

it('iterates every user when no userId is given (scheduler context)', function (): void {
    Queue::fake();
    ['user' => $first] = dueBackupSetup();
    ['user' => $second] = dueBackupSetup();

    (new CreateBackupJob)->handle();

    Queue::assertPushed(RunBackupPlanJob::class, 2);
});

it('handles invalid cron expressions without dispatching', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['schedule_cron' => 'bogus']);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('handles an invalid stored schedule timezone without dispatching', function (): void {
    Queue::fake();
    ['user' => $user] = dueBackupSetup(['schedule_timezone' => 'il']);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('uses the plan timezone for due-gating when set', function (): void {
    Queue::fake();
    // 2026-09-10 23:00 UTC == 2026-09-11 01:00 in Europe/Berlin. With cron at
    // 02:00 Berlin, the run at 01:00 Berlin is NOT yet due.
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 23, 0, 0, 'UTC'));
    ['user' => $user] = dueBackupSetup([
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => 'Europe/Berlin',
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

it('sends exactly one notification when server has no preferred destination', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // No preferred backup destination set
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    // Should not dispatch backup job
    Queue::assertNotPushed(RunBackupPlanJob::class);

    // Should send exactly one notification
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1);
});

it('does not send second notification on same day', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // No preferred backup destination set
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    // First run
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class);

    // Second run same day - should not send another notification
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1); // Exactly one
});

it('sends notification again next day', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // No preferred backup destination set
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    // First run
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class);

    // Second run next day
    Carbon::setTestNow(Carbon::create(2026, 9, 12, 5, 0, 0, 'UTC'));
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 2); // Total of two

    Carbon::setTestNow();
});

it('keys the skip notification on the plan-timezone day, not the app-timezone day', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // No preferred backup destination set
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 0 * * *',
        'schedule_timezone' => 'Europe/Berlin',
    ]);

    // 2026-09-11 22:30 UTC == 2026-09-12 00:30 Europe/Berlin (plan day = Sep 12).
    // Cron at 00:00 Berlin is already due.
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 22, 30, 0, 'UTC'));
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1);

    // 2026-09-12 10:00 UTC == 2026-09-12 12:00 Europe/Berlin — the SAME plan day,
    // but the app-timezone (UTC) calendar day has advanced. The once-per-day cache
    // key must track the plan-tz day, so no second notification is sent.
    Carbon::setTestNow(Carbon::create(2026, 9, 12, 10, 0, 0, 'UTC'));
    (new CreateBackupJob($user->id))->handle();
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1);
});

it('sends notification when preferred destination points to deleted row', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);
    $destination->delete(); // Destination no longer exists

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    // Should not dispatch backup job
    Queue::assertNotPushed(RunBackupPlanJob::class);

    // Should send exactly one notification
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1);
});

it('sends notification when preferred destination belongs to different user', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]); // Owned by different user
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_cron' => '0 2 * * *',
    ]);

    (new CreateBackupJob($user->id))->handle();

    // Should not dispatch backup job
    Queue::assertNotPushed(RunBackupPlanJob::class);

    // Should send exactly one notification
    Notification::assertSentTo($user, BackupPlanSkippedNotification::class, 1);
});

it('dispatches RunBackupPlanJob and sends no notification on happy path', function (): void {
    Queue::fake();
    Notification::fake();
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup();

    (new CreateBackupJob($user->id))->handle();

    // Should dispatch backup job
    Queue::assertPushed(RunBackupPlanJob::class, function (RunBackupPlanJob $job) use ($plan, $destination): bool {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });

    // Should send NO notification on the happy path
    Notification::assertNothingSent();
});

it('does not double dispatch when plan is east of UTC (Asia/Jerusalem)', function (): void {
    Queue::fake();
    // 2026-09-11 05:00 UTC == 2026-09-11 08:00 in Asia/Jerusalem (UTC+3 IDT in Sept).
    // Cron at 02:00 Jerusalem already fired; plan is due.
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup([
        'schedule_timezone' => 'Asia/Jerusalem',
    ]);

    // A run from the PREVIOUS UTC day that appears as early-local-morning today.
    // Fixed window (Sep 10 21:00 UTC – Sep 11 20:59 UTC) contains this timestamp → guard blocks.
    // Buggy window (naive Sep 11 00:00–23:59 UTC) misses this timestamp → dispatches.
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($plan->server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::create(2026, 9, 10, 22, 30, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertNotPushed(RunBackupPlanJob::class);
    // Dead-assertion: if the guard were reverted to wall-clock-vs-UTC, the 22:30 UTC Sep 10
    // started_at would fall outside the local-window and dispatch would proceed (double dispatch).
});

it('does not skip day when plan is west of UTC (America/Los_Angeles)', function (): void {
    Queue::fake();
    // 2026-09-11 15:00 UTC == 2026-09-11 08:00 in America/Los_Angeles (UTC-7 PDT in Sept).
    // Cron at 02:00 LA already fired; plan is due.
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 15, 0, 0, 'UTC'));
    ['user' => $user, 'plan' => $plan, 'destination' => $destination] = dueBackupSetup([
        'schedule_timezone' => 'America/Los_Angeles',
    ]);

    // A run from YESTERDAY evening local that appears as inside today's buggy UTC window.
    // Fixed window (Sep 11 07:00 – Sep 12 06:59 UTC) does NOT contain this timestamp → guard does not block → today's backup must dispatch.
    // Buggy window (naive Sep 11 00:00–23:59 UTC) contains this timestamp → guard blocks → today's run silently skipped.
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($plan->server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::create(2026, 9, 11, 3, 0, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    Queue::assertPushed(RunBackupPlanJob::class, function (RunBackupPlanJob $job) use ($plan, $destination): bool {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });
    // Dead-assertion: if the guard were reverted to wall-clock-vs-UTC, the 03:00 UTC
    // started_at would fall inside the local-window and guard would block → today's run skipped.
});

it('skips a plan with a never-matching cron and continues processing later users/plans', function (): void {
    Queue::fake();
    Log::spy();
    $resultA = dueBackupSetup([
        'schedule_cron' => '0 0 30 2 *', // Factory-valid but never matches (Feb 30)
    ]);

    $userA = $resultA['user'];
    $planA = $resultA['plan'];
    $destinationA = $resultA['destination'];

    // Create a second user with a valid due plan that should be scheduled
    $resultB = dueBackupSetup([
        'schedule_cron' => '0 2 * * *', // Valid and due
    ]);
    $userB = $resultB['user'];
    $planB = $resultB['plan'];
    $destinationB = $resultB['destination'];

    (new CreateBackupJob)->handle();

    // Plan A should be skipped (never-matching cron)
    Queue::assertNotPushed(RunBackupPlanJob::class, fn (RunBackupPlanJob $job): bool => $job->planId === $planA->id);

    // Plan B should still be scheduled
    Queue::assertPushed(RunBackupPlanJob::class, fn (RunBackupPlanJob $job): bool => $job->planId === $planB->id);

    // Assert the warning log was fired for the skipped plan
    Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) use ($planA) {
        return str_contains($message, 'invalid cron expression')
            && $context['plan_id'] === $planA->id
            && $context['cron'] === '0 0 30 2 *';
    });
});
