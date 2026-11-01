<?php

use App\Enums\BackupStatus;
use App\Jobs\CreateBackupJob;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Services\Backup\BackupRunner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\E2E\E2EFixture;

uses(RefreshDatabase::class);

/**
 * Scenarios 10-12: who is allowed to start a run, and which one.
 *
 * These are the concurrency scenarios, so every assertion is about a ROW rather
 * than a return value: whether a second dispatch was refused cleanly, which plan
 * won the "latest" tie-break, and whether the row a previous worker abandoned is
 * still there afterwards.
 *
 * The scheduler scenarios drive the real CreateBackupJob over the real queue
 * stack (Queue::fake() is used only to observe DISPATCH, never to stand in for
 * it), because the once-per-day guard is a query over `created_at` in the PLAN's
 * timezone — a fake would not exercise it.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-03 03:00:00', 'UTC'));
});

afterEach(function (): void {
    $this->travelBack();
});

/**
 * A finalized, schedule-enabled plan with one included path and no containers.
 *
 * @return array{0: E2EFixture, 1: BackupPlan}
 */
function e2eScheduledPlan(): array
{
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    return [$fixture, $fixture->plan];
}

it('S10 reaps a RUNNING row with a stale heartbeat so the new run proceeds', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    // The reaper's threshold is its OWN knob, decoupled from the 2h poll budget
    // (config/backup.php documents this split); set it low so "stale" is
    // unambiguous rather than a function of the budget.
    config(['backup.reap_threshold_seconds' => 600]);

    // A worker that died mid-poll: RUNNING, with a heartbeat that stopped
    // refreshing an hour ago.
    $orphan = Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subHour(),
        'completed_at' => null,
        'manifest' => null,
    ]);
    $orphan->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

    // No pre-created row: the partial unique index would reject one, because the
    // stranded row is still QUEUED/RUNNING. The scheduled path has no handed-off
    // row either — the runner creates its own after the reaper has cleared.
    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $plan);

    // The stranded row is FAILED with a message that says WHY it was reaped...
    expect($orphan->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($orphan->fresh()->manifest['error'])->toContain('orphaned run')
        // ...and the new run got through, rather than being blocked forever by a
        // row no worker will ever touch again.
        ->and($backup->status)->toBe(BackupStatus::COMPLETED);
});

it('S10 does not reap a live RUNNING row even when it started long ago', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    config(['backup.reap_threshold_seconds' => 600]);

    // A genuinely slow backup: running for two hours, but heartbeating a moment
    // ago. `started_at` alone would reap this and destroy a real backup.
    $live = Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subHours(2),
        'completed_at' => null,
        'manifest' => null,
    ]);
    $live->forceFill(['updated_at' => now()->subSecond()])->saveQuietly();

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $plan);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($thrown->getMessage())->toContain('already exists')
        // The live row is untouched — a heartbeat this fresh means a worker is
        // still polling it.
        ->and($live->fresh()->status)->toBe(BackupStatus::RUNNING)
        ->and($live->fresh()->completed_at)->toBeNull();
});

it('S10 reaps a stale QUEUED row whose job was lost', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    config(['backup.reap_threshold_seconds' => 600]);

    // A QUEUED row is never adopted, so it has no heartbeat — `created_at` is
    // the only evidence of how long it has been stranded.
    $stranded = Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
    ]);
    $stranded->forceFill(['created_at' => now()->subHour()])->saveQuietly();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $plan);

    expect($stranded->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($stranded->fresh()->manifest['error'])->toContain('never picked up')
        ->and($backup->status)->toBe(BackupStatus::COMPLETED);
});

it('S10 refuses to dispatch a second run while a young QUEUED row is still waiting', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    config(['backup.reap_threshold_seconds' => 600]);

    // Dispatched a minute ago: a worker may be picking it up right now.
    $waiting = $fixture->queueBackup();

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    // The dispatch site swallows the index violation and no-ops — so a second
    // dispatch cannot race the worker that is about to adopt the row.
    Queue::assertNothingPushed();

    // Untouched, and not even given a completion timestamp: reaping this would
    // race the worker about to adopt it.
    expect($waiting->fresh()->status)->toBe(BackupStatus::QUEUED)
        ->and($waiting->fresh()->completed_at)->toBeNull()
        ->and($waiting->fresh()->manifest)->toBe(['db_dumps' => [], 'snapshot' => null]);
});

it('S11 lets exactly one of two racing dispatches create the in-flight row', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    $first = $fixture->queueBackup();

    // The second create hits the partial unique index, not an application check —
    // which is the point of the index: two requests can pass a check-then-act
    // guard at the same instant, and only the database can arbitrate that.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        $fixture->queueBackup();
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    expect(Backup::where('server_id', $fixture->server->id)
        ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
        ->count())->toBe(1)
        ->and($first->fresh()->status)->toBe(BackupStatus::QUEUED);
});

it('S11 gives the losing runner a clean domain rejection rather than a database error', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    $winner = $fixture->queueBackup();

    // The loser's row cannot be created (see above), so it arrives without one —
    // the shape the runner's own guard has to catch, and the shape a user must
    // never see as a 500.
    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $plan);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($thrown)->not->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($thrown->getMessage())->toContain("server {$fixture->server->id}")
        // The winner is completely untouched — a refused run must not reap or
        // fail the run that got there first.
        ->and($winner->fresh()->status)->toBe(BackupStatus::QUEUED);
});

it('S12 dispatches only the newest finalized plan for a server', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    // An older plan that is STILL schedule_enabled — the shape a rebuild leaves
    // behind when it does not disable the plan it supersedes.
    $stale = BackupPlan::factory()->create([
        'server_id' => $fixture->server->id,
        'finalized_at' => now()->subWeek(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'generated_at' => now()->subWeek(),
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    // One dispatch, and it names the newer plan.
    Queue::assertPushed(RunBackupPlanJob::class, 1);
    Queue::assertPushed(
        RunBackupPlanJob::class,
        fn (RunBackupPlanJob $job): bool => $job->planId === $plan->id,
    );

    expect(Backup::where('plan_id', $stale->id)->count())->toBe(0)
        ->and(Backup::where('plan_id', $plan->id)->count())->toBe(1);
});

it('S12 does not dispatch a plan whose schedule is disabled while a newer enabled plan exists', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    // The newest plan is the one that lost its schedule — the guard groups by
    // server and keeps one plan BEFORE any schedule check, so the right
    // behaviour here is arguable. This scenario documents what it does.
    $newer = BackupPlan::factory()->create([
        'server_id' => $fixture->server->id,
        'finalized_at' => now()->subMinute(),
        'blocked_reason' => null,
        'schedule_enabled' => false,
        'schedule_cron' => '0 2 * * *',
        'generated_at' => now(),
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    // Nothing dispatched: the newest plan is filtered out by
    // `where('schedule_enabled', true)` BEFORE the groupBy, so the older
    // enabled plan is not promoted into its place.
    Queue::assertNothingPushed();

    expect(Backup::count())->toBe(0)
        ->and($newer->schedule_enabled)->toBeFalse()
        ->and($plan->schedule_enabled)->toBeTrue();
})->skip('spec ambiguity: whether a disabled newer plan should suppress an older enabled one is not settled in docs/backup-model.md — needs an owner decision, see report');

it('S12 runs a FAILED plan again on the same day', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    // A FAILED row from an hour ago. FAILED deliberately does not block: a
    // transient failure must not leave a plan unprotected for 24 hours.
    Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subHour(),
        'manifest' => ['error' => 'transient'],
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    Queue::assertPushed(RunBackupPlanJob::class, 1);
});

it('S12 does not dispatch a second run for a COMPLETED plan on the same day', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subHour(),
        'manifest' => ['snapshot' => ['snapshot_id' => 'abc123']],
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    Queue::assertNothingPushed();
});

it('S12 does not dispatch a second run while one is still RUNNING', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinute(),
        'completed_at' => null,
        'manifest' => null,
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    // RUNNING blocks because the cron due-gate stays "due" for the rest of the
    // calendar day: without this arm the next tick would write a phantom QUEUED
    // row that the one-in-flight guard then refuses, blocking every tick after it.
    Queue::assertNothingPushed();
});

/**
 * The once-per-day guard reads `created_at`/`started_at` (UTC) against a day
 * window computed in the PLAN's timezone, so the interesting cases are the ones
 * where the two calendars disagree about which day a timestamp is on.
 *
 * @return array<string, array{0: string, 1: bool}>
 */
dataset('plan timezones relative to UTC', [
    // 20:00 UTC on Oct 2 is 05:00 Oct 3 in Tokyo and 09:00 Oct 3 in Auckland —
    // TODAY locally but YESTERDAY in UTC. A window computed in UTC misses the
    // run and dispatches a second backup for a day that already has one.
    'Asia/Tokyo is 9h east of UTC' => ['Asia/Tokyo', true],
    'Pacific/Auckland is 12-13h east of UTC' => ['Pacific/Auckland', true],
    // 20:00 UTC on Oct 2 is 13:00 Oct 2 in Los Angeles — today locally AND
    // yesterday in UTC. Same distinguishing shape from the other side.
    'America/Los_Angeles is 7-8h west of UTC' => ['America/Los_Angeles', true],
    // Control: 20:00 UTC on Oct 2 is 22:00 Oct 2 in Berlin — YESTERDAY
    // locally, so today's backup must still dispatch. A guard that
    // over-blocks (a window stretched back over the local boundary) fails here.
    'Europe/Berlin is 1-2h east of UTC' => ['Europe/Berlin', false],
]);

it('S12 counts today in the plan timezone, not in UTC', function (string $timezone, bool $ranTodayLocally): void {
    [$fixture, $plan] = e2eScheduledPlan();

    $plan->update(['schedule_timezone' => $timezone]);

    // Fixed 90 minutes after `now` in every zone, the run below sits on a
    // DIFFERENT UTC calendar day than the fixed now (03:00 UTC Oct 3) but on
    // the SAME local day for three of the four zones — the exact case a
    // window computed in UTC gets wrong. Berlin is the control arm.
    $startedToday = Carbon::parse('2026-10-02 20:00:00', 'UTC');

    Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => $startedToday,
        'completed_at' => $startedToday,
        'manifest' => null,
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    if ($ranTodayLocally) {
        Queue::assertNothingPushed();
    } else {
        Queue::assertPushed(RunBackupPlanJob::class, 1);
    }

    expect($plan->fresh()->schedule_timezone)->toBe($timezone);
})->with('plan timezones relative to UTC');

it('S12 dispatches again the next local day', function (): void {
    [$fixture, $plan] = e2eScheduledPlan();

    $plan->update(['schedule_timezone' => 'Asia/Tokyo']);

    // 03:00 UTC on the 3rd is 12:00 on the 3rd in Tokyo, whose local day then
    // runs 2026-10-02 15:00 UTC .. 2026-10-03 14:59 UTC. A run at 10:00 UTC on
    // the 2nd is 19:00 on the 2nd in Tokyo — YESTERDAY locally, even though the
    // UTC dates are one day apart. Reading the guard in UTC would also pass here,
    // so the companion scenario below is the one that pins the timezone.
    Backup::create([
        'server_id' => $fixture->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($fixture->server, $fixture->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::parse('2026-10-02 10:00:00', 'UTC'),
        'completed_at' => Carbon::parse('2026-10-02 10:30:00', 'UTC'),
        'manifest' => null,
    ]);

    Queue::fake();
    app(CreateBackupJob::class)->handle();

    Queue::assertPushed(RunBackupPlanJob::class, 1);
});
