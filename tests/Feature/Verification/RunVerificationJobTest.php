<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\CreateRestoreTestVerificationRunsJob;
use App\Jobs\RunVerificationJob;
use App\Models\BackupPlan;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Verification\IntegrityRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationCadence;
use App\Services\Verification\VerificationRunLifecycle;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;

/**
 * Feature tests for RunVerificationJob — the single entry point that executes a
 * verification run, for every producer (on-demand trigger + both scheduled
 * creation jobs).
 *
 * These drive the dispatch through the QUEUE, never a direct `handle()` call on
 * the runner job: both producers force the `redis-long` connection, so the
 * beforeEach drives that connection's driver to `sync`. The job still travels the
 * real queue stack (dispatch → queue → resolve from container → handle), which is
 * the property the old test suite never checked — it asserted a push and nothing
 * more, so a `verification` queue with no Horizon supervisor consuming it (the
 * P1-1 bug) read as green.
 *
 * Fixture helpers (`jobCreateServerFixtures`, `jobMakeRunner`, …) are declared in
 * tests/Pest.php; top-level functions are process-global in Pest, so they are
 * reused rather than redeclared.
 */
beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
        'queue.connections.redis-long.driver' => 'sync',
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('consumes the dispatch: a scheduled QUEUED RESTORE_TEST run reaches PASSED through the queue', function (): void {
    [$server] = jobCreateServerFixtures();
    $executed = [];
    app()->instance(RestoreTestRunner::class, jobMakeRunner($server, $executed));

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'verification_enabled' => true,
    ]);

    (new CreateRestoreTestVerificationRunsJob($server->user_id))
        ->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

    // Terminal on return, with no direct handle() call anywhere in the test: the
    // row got there because a worker consumed the `verification` queue.
    $run = VerificationRun::sole();

    expect($run->kind)->toBe(VerificationRunKind::RESTORE_TEST)
        ->and($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull();

    // The run is more than a row: the score refresh the job performs also landed.
    expect(RecoveryScore::where('server_id', $server->id)->latest()->first())->not->toBeNull();
});

it('unblocks isDue() once the queued run reaches a terminal status', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 2, 4, 0, 0, 'UTC'));

    [$server] = jobCreateServerFixtures();
    $executed = [];
    app()->instance(RestoreTestRunner::class, jobMakeRunner($server, $executed));

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'verification_enabled' => true,
        'verification_restore_interval_minutes' => 60,
    ]);

    $cadence = app(VerificationCadence::class);

    // Never run, nothing in flight → due on the first tick.
    expect($cadence->isDue($plan, VerificationRunKind::RESTORE_TEST))->toBeTrue();

    (new CreateRestoreTestVerificationRunsJob($server->user_id))
        ->handle($cadence, app(StaleInFlightVerificationReaper::class));

    expect(VerificationRun::sole()->status)->toBe(VerificationRunStatus::PASSED);

    // Inside the interval window → not due, but for the interval reason now that
    // the in-flight guard no longer refuses.
    expect($cadence->isDue($plan, VerificationRunKind::RESTORE_TEST))->toBeFalse();

    // Past the interval the plan comes due again. While the scheduled rows stayed
    // QUEUED forever, this is exactly where the cadence died: the in-flight guard
    // refused on every subsequent tick, so no run ever executed and every Recovery
    // Score stayed capped at 50.
    Carbon::setTestNow(Carbon::create(2026, 10, 2, 6, 0, 0, 'UTC'));

    expect($cadence->isDue($plan, VerificationRunKind::RESTORE_TEST))->toBeTrue();
});

it('continues a RUNNING run without re-adopting or throwing', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
    ]);

    $integrity = Mockery::mock(IntegrityRunner::class);
    $integrity->shouldReceive('run')->once();

    expect(fn () => (new RunVerificationJob($run->id))->handle(
        Mockery::mock(RestoreTestRunner::class),
        $integrity,
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    ))->not->toThrow(Throwable::class);
});

it('does not adopt, rewrite, or dispatch follow-up work for a CANCELED row', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::CANCELED,
        'started_at' => now()->subMinutes(3),
        'completed_at' => now()->subMinute(),
        'results' => ['canceled_note' => 'Canceled by operator'],
    ]);

    $startedAt = $run->started_at?->getTimestamp();
    $completedAt = $run->completed_at?->getTimestamp();

    // Strict mocks: any runner call turns into a failure, proving the row is
    // never adopted (QUEUED branch) nor continued (RUNNING branch).
    $restore = Mockery::mock(RestoreTestRunner::class);
    $restore->shouldNotReceive('prepare');
    $restore->shouldNotReceive('verifyNext');
    $restore->shouldNotReceive('finalize');
    $restore->shouldNotReceive('disconnect');

    $integrity = Mockery::mock(IntegrityRunner::class);
    $integrity->shouldNotReceive('run');

    Queue::fake();

    (new RunVerificationJob($run->id))->handle(
        $restore,
        $integrity,
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    // No follow-up RunVerificationJob was chained for the canceled run.
    Queue::assertNotPushed(RunVerificationJob::class);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::CANCELED)
        ->and($run->started_at?->getTimestamp())->toBe($startedAt)
        ->and($run->completed_at?->getTimestamp())->toBe($completedAt)
        ->and($run->results)->toBe(['canceled_note' => 'Canceled by operator']);
});

it('routes an INTEGRITY run through IntegrityRunner, never the restore-test path', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    // The restore path must not run for an integrity row — verification-model.md
    // §1 keeps the cheap checksum pass separate from the expensive scratch
    // restore, so routing it here would burn a full snapshot restore per tick.
    $restore = Mockery::mock(RestoreTestRunner::class);
    $restore->shouldNotReceive('run');

    // The integrity path IS the runner for this kind. The strict mock proves the
    // dispatch reached it after the row was adopted.
    $integrity = Mockery::mock(IntegrityRunner::class);
    $integrity->shouldReceive('run')
        ->once()
        ->with(Mockery::on(fn (VerificationRun $r): bool => $r->getKey() === $run->getKey()));

    (new RunVerificationJob($run->id))->handle(
        $restore,
        $integrity,
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    // Adopted (QUEUED → RUNNING) before the runner ran, and no Recovery Score
    // recalculation for INTEGRITY.
    expect($run->refresh()->status)->toBe(VerificationRunStatus::RUNNING)
        ->and(RecoveryScore::where('server_id', $server->id)->count())->toBe(0);
});

it('routes onto the redis-long connection and verification queue with a bounded try/timeout', function (): void {
    $job = new RunVerificationJob(1);

    expect($job->connection)->toBe('redis-long')
        ->and($job->queue)->toBe('verification')
        ->and($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(7800);
});

it('declares a verification supervisor that consumes the verification queue', function (): void {
    // The dispatch is dead without this: no supervisor, no consumer, a QUEUED row
    // that nothing ever closes (P1-1).
    $config = require base_path('config/horizon.php');

    expect($config['defaults']['verification'])->toBeArray()
        ->and($config['defaults']['verification']['queue'])->toBe(['verification'])
        ->and($config['defaults']['verification']['connection'])->toBe('redis-long')
        ->and($config['environments']['production']['verification'])->toBeArray();
});

it('keeps the verification timeout budget above the restore poll ceiling', function (): void {
    $job = new RunVerificationJob(1);

    expect($job->timeout)->toBe(7800)
        ->and(config('horizon.defaults.verification.timeout'))->toBe(7800)
        ->and(config('horizon.environments.*.verification.timeout'))->toBe(7800)
        ->and(config('queue.connections.redis-long.retry_after'))->toBe(8100)
        ->and(config('verification.max_run_seconds'))->toBe(7800)
        ->and(config('backup.max_run_seconds'))->toBe(7200);
});
