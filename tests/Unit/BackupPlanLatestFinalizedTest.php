<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\VerificationRunKind;
use App\Jobs\RunBackupPlanJob;
use App\Jobs\RunMigrationJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Notifications\BackupsPausedNotification;
use App\Services\Backup\BackupRunner;
use App\Services\DuePlanScheduler;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * "The newest finalized, unblocked plan for a server" is a single contract
 * (BackupPlan::latestFinalizedFor) consumed by four sites. This file pins the
 * ordering — newest by finalized_at, tie-broken by id — and proves all four
 * sites agree when a plan is generated later than the current one but finalized
 * earlier (the divergence that made newest-by-generated_at / newest-by-id wrong).
 */
test('latestFinalizedFor returns the newest finalized unblocked plan by finalized_at then id', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $now = CarbonImmutable::now();

    // Newer generated, older finalized — must lose.
    $older = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => $now,
        'finalized_at' => $now->subDays(3),
        'blocked_reason' => null,
    ]);

    // Older generated, newer finalized — must win.
    $newest = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => $now->subDays(5),
        'finalized_at' => $now->subDay(),
        'blocked_reason' => null,
    ]);

    // Blocked and newest by every column — must be ignored.
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => $now,
        'finalized_at' => $now,
        'blocked_reason' => 'UNKNOWN paths pending classification',
    ]);

    $resolved = BackupPlan::latestFinalizedFor($server);

    expect($resolved?->id)->toBe($newest->id)
        ->and($resolved?->id)->not->toBe($older->id);
});

test('latestFinalizedFor breaks a finalized_at tie on the newest id', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $finalizedAt = CarbonImmutable::now()->subHour();

    $first = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => $finalizedAt,
        'blocked_reason' => null,
    ]);

    $second = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => $finalizedAt,
        'blocked_reason' => null,
    ]);

    expect(BackupPlan::latestFinalizedFor($server)?->id)->toBe(max($first->id, $second->id));
});

test('DuePlanScheduler suppresses a server when the newest plan pauses its schedule', function (): void {
    Queue::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    // A superseded plan that still carries schedule_enabled=true — the shape left
    // behind before the builder started disabling the plan it supersedes.
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now()->subDay(),
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    // The newest finalized plan is paused. It must suppress the server entirely,
    // not lose to the superseded enabled plan (B2E-4).
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now(),
        'finalized_at' => now(),
        'blocked_reason' => null,
        'schedule_enabled' => false,
        'schedule_cron' => '0 2 * * *',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Queue::assertNothingPushed();
});

test('all four latest-plan sites resolve the same newest finalized unblocked plan', function (): void {
    Queue::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $target = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    // Newer generated, older finalized — the pre-consolidation scheduler would
    // pick this one (generated_at desc), and the pre-consolidation migration
    // guard would pick the blocked row below (id desc). Both are wrong.
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now(),
        'finalized_at' => now()->subDays(3),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'verification_enabled' => true,
    ]);

    // The newest finalized, unblocked plan every site must pick.
    $expected = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now()->subDays(5),
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'verification_enabled' => true,
    ]);

    // Blocked, and newest by every column — must be ignored everywhere.
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now(),
        'finalized_at' => now(),
        'blocked_reason' => 'UNKNOWN paths pending classification',
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'verification_enabled' => true,
    ]);

    // 1. The helper itself.
    expect(BackupPlan::latestFinalizedFor($server)?->id)->toBe($expected->id);

    // 2. DuePlanScheduler dispatches exactly the newest finalized plan.
    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());
    Queue::assertPushed(RunBackupPlanJob::class, 1);
    Queue::assertPushed(
        RunBackupPlanJob::class,
        fn (RunBackupPlanJob $job): bool => $job->planId === $expected->id
    );

    // 3. VerificationCadence resolves the same plan.
    $duePlans = app(VerificationCadence::class)->duePlans(VerificationRunKind::INTEGRITY, now());
    expect($duePlans->pluck('id')->all())->toBe([$expected->id]);

    // 4. RecoveryScoreCalculator resolves the same plan (protected seam).
    $calculator = app(RecoveryScoreCalculator::class);
    $method = new ReflectionMethod($calculator, 'getLatestFinalizedPlan');
    expect($method->invoke($calculator, $server)?->id)->toBe($expected->id);

    // 5. The confirm site selects the plan via latestFinalizedFor; the job
    //    hands that stored plan (and the pre-created backup row) to BackupRunner.
    //    DuePlanScheduler above already created the QUEUED backup row for it.
    $queuedBackup = Backup::query()
        ->where('server_id', $server->id)
        ->where('plan_id', $expected->id)
        ->where('status', BackupStatus::QUEUED)
        ->firstOrFail();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $queuedBackup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->with(
            Mockery::on(fn (Server $s): bool => $s->id === $server->id),
            Mockery::type(BackupDestination::class),
            Mockery::on(fn (BackupPlan $plan): bool => $plan->id === $expected->id),
            Mockery::on(fn (Backup $queued): bool => $queued->id === $queuedBackup->id),
            Mockery::type('int'),
        )
        ->andReturnUsing(function (Server $s, BackupDestination $d, BackupPlan $p, Backup $queued, ?int $restoreId = null): Backup {
            $queued->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap-latest-plan',
                'completed_at' => now(),
            ]);

            return $queued->fresh();
        });

    (new RunMigrationJob($server->id, $target->id, $queuedBackup->id, $restore->id))->handle($runner);

    expect(Restore::query()->where('target_server_id', $target->id)->count())->toBe(1);
});

test('DuePlanScheduler dispatches a due plan whose schedule_timezone is empty without throwing', function (): void {
    Queue::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now()->subDay(),
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => '',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Queue::assertPushed(RunBackupPlanJob::class);
});

test('test_a_review_pending_latest_plan_mails_the_user_once', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Notification::assertSentTo($user, BackupsPausedNotification::class);
});

test('test_the_paused_mail_sends_once_per_day', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());
    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Notification::assertSentTo($user, BackupsPausedNotification::class, 1);
});

test('test_a_server_with_no_plan_never_gets_the_paused_mail', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Notification::assertNotSentTo($user, BackupsPausedNotification::class);
});

test('test_a_deliberately_disabled_latest_plan_gets_no_paused_mail', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => null,
        'schedule_enabled' => false,
        'schedule_cron' => '0 2 * * *',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Notification::assertNotSentTo($user, BackupsPausedNotification::class);
});

test('test_a_finalized_plan_gets_no_paused_mail', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($user->id, CarbonImmutable::now());

    Notification::assertNotSentTo($user, BackupsPausedNotification::class);
});

test('test_a_deleted_user_gets_nothing_dispatched_or_mailed', function (): void {
    Queue::fake();
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $nonexistentUserId = 999999;

    DB::statement('SET session_replication_role = replica');

    try {
        $server = Server::factory()->create(['user_id' => $nonexistentUserId]);

        BackupPlan::factory()->create([
            'server_id' => $server->id,
            'finalized_at' => null,
            'schedule_enabled' => true,
            'schedule_cron' => '0 2 * * *',
        ]);
    } finally {
        DB::statement('SET session_replication_role = DEFAULT');
    }

    app(DuePlanScheduler::class)->dispatchDuePlansForUser($nonexistentUserId, CarbonImmutable::now());

    Notification::assertNothingSent();
    Queue::assertNotPushed(RunBackupPlanJob::class);
});
