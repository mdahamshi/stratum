<?php

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationJob;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Services\AuditLogger;
use App\Services\Verification\IntegrityRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationRunLifecycle;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
        'queue.connections.redis-long.driver' => 'sync',
    ]);
});

function multiAppSetup(int $childCount = 3): array
{
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $apps = [$application];
    for ($i = 1; $i < $childCount; $i++) {
        $apps[] = Application::factory()->create([
            'server_id' => $server->id,
            'image' => 'lscr.io/linuxserver/nginx:latest',
            'name' => "app-{$i}",
            'container_name' => "app-{$i}",
            'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
        ]);
    }

    foreach ($apps as $app) {
        VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $app->id,
            'application_name' => $app->name,
            'status' => VerificationRunApplicationStatus::PENDING,
        ]);
    }

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    return [$server, $backup, $run, $apps];
}

it('processes one child and dispatches one follow-up for a three-child run', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect(Queue::pushed(RunVerificationJob::class))->toHaveCount(1);

    $rows = VerificationRunApplication::where('verification_run_id', $run->id)->orderBy('id')->get();
    expect($rows[0]->status)->not->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[1]->status)->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[2]->status)->toBe(VerificationRunApplicationStatus::PENDING);

    expect($run->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('processes the second child and dispatches the third on the follow-up', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    $followUp = Queue::pushed(RunVerificationJob::class)[0];

    $executed2 = [];
    $runner2 = jobMakeRunner($server, $executed2);

    $followUp->handle(
        $runner2,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect(Queue::pushed(RunVerificationJob::class))->toHaveCount(2);

    $rows = VerificationRunApplication::where('verification_run_id', $run->id)->orderBy('id')->get();
    expect($rows[0]->status)->not->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[1]->status)->not->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[2]->status)->toBe(VerificationRunApplicationStatus::PENDING);

    expect($run->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('finalizes and recalculates the score on the third invocation', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    $followUp1 = Queue::pushed(RunVerificationJob::class)[0];

    $executed2 = [];
    $runner2 = jobMakeRunner($server, $executed2);
    $followUp1->handle(
        $runner2,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    $followUp2 = Queue::pushed(RunVerificationJob::class)[1];

    $executed3 = [];
    $runner3 = jobMakeRunner($server, $executed3);
    $followUp2->handle(
        $runner3,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect(Queue::pushed(RunVerificationJob::class))->toHaveCount(2);

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and(RecoveryScore::where('server_id', $server->id)->count())->toBeGreaterThan(0);
});

it('does not re-adopt a RUNNING run', function (): void {
    Queue::fake();

    [$server, $backup, $run, $apps] = multiAppSetup(3);

    // Flip to RUNNING as if adopted already.
    $run->update(['status' => VerificationRunStatus::RUNNING, 'started_at' => now()]);

    $lifecycle = Mockery::mock(VerificationRunLifecycle::class);
    $lifecycle->shouldNotReceive('adopt');

    $runner = Mockery::mock(RestoreTestRunner::class);
    $runner->shouldReceive('prepare')->once();
    $runner->shouldReceive('verifyNext')->once()->andReturn(true);
    $runner->shouldNotReceive('finalize');

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldNotReceive('calculate');

    expect(fn () => (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        $calculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        $lifecycle,
    ))->not->toThrow(Throwable::class);

    expect(Queue::pushed(RunVerificationJob::class))->toHaveCount(1);

    Mockery::close();
});

it('returns without finalizing or recalculating when prepare fails', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Make prepare fail: no completed backup.
    $backup->update(['status' => BackupStatus::RUNNING]);

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldNotReceive('calculate');

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        $calculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED);
});

it('keeps the INTEGRITY path unchanged', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $integrity = Mockery::mock(IntegrityRunner::class);
    $integrity->shouldReceive('run')->once();

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldNotReceive('calculate');

    (new RunVerificationJob($run->id))->handle(
        Mockery::mock(RestoreTestRunner::class),
        $integrity,
        $calculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect($run->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('stops finalizing when verifyNext fails the run on a missing pinned backup', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    // Pin the run to a backup that does not exist.
    $run->update(['results' => ['backup_id' => 999999]]);

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldNotReceive('calculate');

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        $calculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No completed restorable backup found')
        ->and($run->results['error'])->not->toContain('Failed applications:');

    $logs = AuditLog::where('action', AuditAction::VERIFICATION_RUN)
        ->where('resource_id', $run->id)
        ->get();

    expect($logs)->toHaveCount(1);

    Mockery::close();
});

it('releases the server exactly once on a RESTORE_TEST invocation', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    $executed = [];
    $disconnected = [];
    $runner = jobMakeRunner($server, $executed, [], $disconnected);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect($disconnected)->toHaveCount(1)
        ->and($disconnected[0]->is($server))->toBeTrue();

    Mockery::close();
});

it('releases the server when verifyNext throws', function (): void {
    Queue::fake();
    [$server, $backup, $run, $apps] = multiAppSetup(3);

    $disconnected = [];
    $runner = Mockery::mock(RestoreTestRunner::class);
    $runner->shouldReceive('prepare')->once();
    $runner->shouldReceive('verifyNext')->once()->andThrow(new RuntimeException('boom'));
    $runner->shouldNotReceive('finalize');
    $runner->shouldReceive('disconnect')
        ->once()
        ->with(Mockery::type(Server::class))
        ->andReturnUsing(function (Server $s) use (&$disconnected): void {
            $disconnected[] = $s;
        });

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldNotReceive('calculate');

    expect(fn () => (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        $calculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    ))->toThrow(RuntimeException::class);

    expect($disconnected)->toHaveCount(1);

    Mockery::close();
});
