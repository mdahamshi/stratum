<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationJob;
use App\Jobs\RunVerificationNowJob;
use App\Models\AuditLog;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Backup\ResticCheckResult;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Verification\IntegrityRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationCadence;
use App\Services\Verification\VerificationRunLifecycle;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;

/**
 * Build a fully wired IntegrityRunner with a canned executor that returns
 * a passing restic check result.
 *
 * @param  array{check_result?: ResticCheckResult}  $overrides
 */
function jobMakeIntegrityRunner(Server $server, array &$executed, array $overrides = []): IntegrityRunner
{
    $checkResult = $overrides['check_result'] ?? ResticCheckResult::passed();

    $executor = Mockery::mock(ServerExecutor::class);

    // Build a restic check plain-text output that passes the parser
    $passedOutput = "using repository restic repo\n".
                    "created 2024-01-01 12:00:00\n".
                    "check repository\n".
                    "no errors were found\n";

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $passedOutput): CommandResult {
            $executed[] = $command;

            // docker image inspect preflight (default: present)
            if (str_contains($command, 'docker image inspect')) {
                return new CommandResult(0, '[]');
            }

            // docker pull preflight (default: success)
            if (str_contains($command, 'docker pull')) {
                return new CommandResult(0, 'pulled');
            }

            // mkdir -p for restic cache directory
            if (str_starts_with($command, 'mkdir -p')) {
                return new CommandResult(0, '');
            }

            // restic check --read-data launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'check') && str_contains($command, '--read-data')) {
                return new CommandResult(0, 'check-container-id');
            }

            // docker inspect for check container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for check container - return plain text restic output
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, $passedOutput);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return new IntegrityRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RecoveryScoreCalculator(app(VerificationCadence::class)),
        app(AuditLogger::class),
    );
}

/**
 * Feature tests for RunVerificationNowJob — the on-demand trigger.
 *
 * Its whole responsibility is: reap stale in-flight rows, refuse if a real run is
 * in flight, create the QUEUED row, and dispatch RunVerificationJob. The restore
 * path itself is RunVerificationJob's (covered in RunVerificationJobTest).
 *
 * `redis-long` is the connection this job forces; the beforeEach drives that
 * connection's driver to `sync` so the queue actually CONSUMES the dispatch in the
 * tests that need it, and the rest fake the queue to pin the push.
 */
beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
        'queue.connections.redis-long.driver' => 'sync',
    ]);
});

it('consumes the verification queue: the dispatched RunVerificationJob runs and the row reaches a terminal status', function (): void {
    [$server] = jobCreateServerFixtures();

    $executed = [];
    app()->instance(RestoreTestRunner::class, jobMakeRunner($server, $executed));

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    // The old assertion here was `Queue::assertPushed(...)`, which stayed green
    // with NO supervisor consuming the `verification` queue — the P1-1 bug read
    // as a passing test. What the button actually promises is a finished run, so
    // that is what is asserted: the dispatch is consumed, through the queue, with
    // no direct handle() call on the runner job anywhere in the test.
    $run = VerificationRun::sole();

    expect($run->kind)->toBe(VerificationRunKind::RESTORE_TEST)
        ->and($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and(RecoveryScore::where('server_id', $server->id)->latest()->first())->not->toBeNull();
});

it('consumes the verification queue for INTEGRITY kind: the dispatched RunVerificationJob runs and the row reaches a terminal status', function (): void {
    [$server] = jobCreateServerFixtures();

    $executed = [];
    app()->instance(IntegrityRunner::class, jobMakeIntegrityRunner($server, $executed));

    (new RunVerificationNowJob($server->id, VerificationRunKind::INTEGRITY))->handle(app(StaleInFlightVerificationReaper::class));

    $run = VerificationRun::where('kind', VerificationRunKind::INTEGRITY)->sole();

    expect($run->kind)->toBe(VerificationRunKind::INTEGRITY)
        ->and($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and(RecoveryScore::where('server_id', $server->id)->exists())->toBeFalse();
});

it('routes RunVerificationJob onto the redis-long connection and verification queue', function (): void {
    Queue::fake();

    $server = Server::factory()->create();

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    Queue::assertPushed(RunVerificationJob::class, function (RunVerificationJob $job) use ($server): bool {
        $run = VerificationRun::where('server_id', $server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->first();

        return $job->verificationRunId === $run->id
            && $job->connection === 'redis-long'
            && $job->queue === 'verification';
    });
});

it('creates a QUEUED RESTORE_TEST run for the server and dispatches that exact row', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->first();

    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(VerificationRunStatus::QUEUED)
        // Create-QUEUED-before-dispatch (docs/adr/0001): the handed-over id IS
        // the row the runner adopts, so a lost job still leaves a visible record.
        ->and(Queue::pushed(RunVerificationJob::class)[0]->verificationRunId)->toBe($run->id);
});

it('creates a QUEUED INTEGRITY run for the server and dispatches that exact row', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    (new RunVerificationNowJob($server->id, VerificationRunKind::INTEGRITY))->handle(app(StaleInFlightVerificationReaper::class));

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::INTEGRITY)
        ->first();

    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(VerificationRunStatus::QUEUED)
        ->and($run->kind)->toBe(VerificationRunKind::INTEGRITY)
        ->and(Queue::pushed(RunVerificationJob::class)[0]->verificationRunId)->toBe($run->id);
});

it('concurrency guard: no-op when RESTORE_TEST already QUEUED', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    $existingRun = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    $runs = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->count();

    expect($runs)->toBe(1)
        ->and($existingRun->fresh()->status)->toBe(VerificationRunStatus::QUEUED)
        ->and(Queue::pushed(RunVerificationJob::class))->toBeEmpty();
});

it('concurrency guard: no-op when RESTORE_TEST already RUNNING', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    $existingRun = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
    ]);

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    $runs = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->count();

    expect($runs)->toBe(1)
        ->and($existingRun->fresh()->status)->toBe(VerificationRunStatus::RUNNING)
        ->and(Queue::pushed(RunVerificationJob::class))->toBeEmpty();
});

it('reaps a stranded QUEUED row before the guard, so a lost job cannot block the server forever', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    // A row whose dispatched job was lost (Horizon restart, queue flush). It is
    // exactly the shape that used to self-block: the guard below refuses while
    // any QUEUED/RUNNING row exists, and nothing was ever going to close it.
    $stranded = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);
    $stranded->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    expect($stranded->fresh()->status)->toBe(VerificationRunStatus::FAILED)
        ->and($stranded->fresh()->results['error'])->toBe('queued run never picked up — reaped');

    // The guard now passes, so this dispatch is not lost too.
    expect(Queue::pushed(RunVerificationJob::class))->toHaveCount(1);
});

it('keeps a fresh QUEUED row in flight — a live run is never reaped', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    $inFlight = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    expect($inFlight->fresh()->status)->toBe(VerificationRunStatus::QUEUED)
        ->and(Queue::pushed(RunVerificationJob::class))->toBeEmpty();
});

it('fail loudly when server does not exist', function (): void {
    $job = new RunVerificationNowJob(999999);

    expect(fn () => $job->handle(app(StaleInFlightVerificationReaper::class)))
        ->toThrow(ModelNotFoundException::class);
});

/*
|--------------------------------------------------------------------------
| Job-outcome audit entries (16l)
|--------------------------------------------------------------------------
|
| The catch that flips the run to FAILED is a status write like any other, so
| it audits too. Driven through the real job handle() with a real
| RestoreTestRunner and a calculator that throws — the reachable path where the
| run ends FAILED but the runner itself already recorded its own outcome.
|
*/

it('a throwable after the runner records the run outcome still writes a FAILURE audit row beside the FAILED status write', function (): void {
    Queue::fake();
    [$server] = jobCreateServerFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldReceive('calculate')
        ->once()
        ->andThrow(new RuntimeException('score calculation exploded'));

    // First, create the QUEUED run and get the dispatched verification job
    (new RunVerificationNowJob($server->id))->handle(app(StaleInFlightVerificationReaper::class));

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->sole();

    $verificationJob = Queue::pushed(RunVerificationJob::class)[0];

    // Now run the verification job which will throw during calculate()
    expect(fn () => $verificationJob->handle($runner, Mockery::mock(IntegrityRunner::class), $calculator, app(StaleInFlightVerificationReaper::class), app(AuditLogger::class), app(VerificationRunLifecycle::class)))
        ->toThrow(RuntimeException::class, 'score calculation exploded');

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED);

    // Two rows, same run: the runner's own SUCCESS, then the job's FAILURE for
    // the outcome the run actually ended on. A single row would leave the audit
    // trail claiming SUCCESS for a FAILED run.
    $logs = AuditLog::where('action', AuditAction::VERIFICATION_RUN)
        ->where('resource_id', $run->id)
        ->orderBy('id')
        ->get();

    expect($logs)->toHaveCount(2)
        ->and($logs[0]->result)->toBe(AuditResult::SUCCESS)
        ->and($logs[1]->result)->toBe(AuditResult::FAILURE)
        ->and($logs[1]->resource_type)->toBe(VerificationRun::class)
        ->and($logs[1]->resource_label)->toBe("Verification run #{$run->id} for {$server->name}")
        ->and($logs[1]->user_id)->toBe($server->user_id)
        ->and($logs[1]->context['verification_run_id'])->toBe($run->id)
        ->and($logs[1]->context['server_id'])->toBe($server->id)
        ->and($logs[1]->context['error'])->toBe('score calculation exploded');
});
