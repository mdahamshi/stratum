<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationNowJob;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\VerificationCadence;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;

/**
 * Feature tests for RunVerificationNowJob.
 *
 * Tests the job's queue routing, concurrency guard, run lifecycle,
 * RecoveryScore refresh, and exception safety.
 */
beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
    ]);
});

/**
 * Build a canned ServerExecutor for restore-test operations.
 *
 * @param  array{snapshot_paths?: list<string>, snapshot_logs?: string, health_inspects?: list<array{stdout: string}>, health_timeout?: bool}  $overrides
 */
function jobCannedRestoreTestExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): ServerExecutor {
    $snapshotPaths = $overrides['snapshot_paths'] ?? ['/srv/jellyfin', '/var/tmp/stratum/1/1/dumps'];
    $snapshotLogs = $overrides['snapshot_logs'] ?? json_encode([['id' => 'abc123', 'paths' => $snapshotPaths]]);

    $healthInspects = $overrides['health_inspects'] ?? [
        ['stdout' => '{"Running":true,"Health":{"Status":"healthy"}}'],
    ];
    $healthTimeout = $overrides['health_timeout'] ?? false;

    $healthCallCount = 0;
    $restorePollCount = 0;
    $snapPollCount = 0;

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $snapshotLogs, &$healthInspects, $healthTimeout, &$healthCallCount, &$restorePollCount, &$snapPollCount): CommandResult {
            $executed[] = $command;

            // --- Restic snapshots container lifecycle ---

            // docker rm -f stratum-restic-snap-* (pre-cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snap-container-id');
            }

            // docker inspect for snapshots container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-snap-')) {
                $snapPollCount++;
                if ($snapPollCount === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $snapshotLogs);
            }

            // --- Restic restore container lifecycle ---

            // docker rm -f stratum-restic-restore-* (pre-cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, '');
            }

            // restic restore launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore') && str_contains($command, '--target')) {
                return new CommandResult(0, 'restore-container-id');
            }

            // docker inspect for restore container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-restore-')) {
                $restorePollCount++;
                if ($restorePollCount === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for restore container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, 'restore finished');
            }

            // --- Scratch container lifecycle ---

            // docker rm -f stratum-restore-test-* (pre-cleanup and final cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restore-test-')) {
                return new CommandResult(0, '');
            }

            // docker run -d --name stratum-restore-test-* (launch scratch)
            if (str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restore-test-')) {
                return new CommandResult(0, 'scratch-container-id');
            }

            // docker inspect for scratch container (health poll)
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restore-test-')) {
                if ($healthTimeout) {
                    // Always running, no health check → outer timeout
                    return new CommandResult(0, '{"Running":true}');
                }

                if (isset($healthInspects[$healthCallCount])) {
                    $result = $healthInspects[$healthCallCount];
                    $healthCallCount++;

                    return new CommandResult(0, $result['stdout']);
                }

                // Default: healthy on second call
                $healthCallCount++;

                return new CommandResult(0, '{"Running":true,"Health":{"Status":"healthy"}}');
            }

            // --- Scratch tree housekeeping ---

            // df -Pk free-space probe on the scratch base dir
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // find for the retention sweep — lists expired scratch trees
            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, '');
            }

            // rm -rf of a scratch tree (teardown or sweep)
            if (str_starts_with($command, 'rm -rf ')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Create standard fixtures: server, destination, COMPLETED backup with
 * snapshot, application with image.
 */
function jobCreateServerFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
    ]);

    return [$server, $destination, $backup, $application];
}

/**
 * Build a fully wired RestoreTestRunner with the canned executor.
 */
function jobMakeRunner(Server $server, array &$executed, array $overrides = []): RestoreTestRunner
{
    $executor = jobCannedRestoreTestExecutor($server, $executed, $overrides);

    return new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor),
        new RestoreTreeRetention($executor),
        app(AuditLogger::class),
    );
}

/**
 * Build a real RecoveryScoreCalculator.
 */
function makeCalculator(): RecoveryScoreCalculator
{
    return new RecoveryScoreCalculator(
        app(VerificationCadence::class),
    );
}

it('dispatches to redis-long connection on verification queue', function (): void {
    Queue::fake();

    $server = Server::factory()->create();

    RunVerificationNowJob::dispatch($server->id);

    Queue::assertPushed(RunVerificationNowJob::class, function ($job) use ($server) {
        return $job->serverId === $server->id
            && $job->connection === 'redis-long'
            && $job->queue === 'verification';
    });
});

it('creates a QUEUED RESTORE_TEST run for the server', function (): void {
    [$server] = jobCreateServerFixtures();

    $job = new RunVerificationNowJob($server->id);
    $runner = Mockery::mock(RestoreTestRunner::class);
    $calculator = Mockery::mock(RecoveryScoreCalculator::class);

    $runner->shouldReceive('run')
        ->once()
        ->with(Mockery::type(VerificationRun::class))
        ->andReturnUsing(function (VerificationRun $run): void {
            $run->update([
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now(),
                'rto_seconds' => 120,
                'results' => ['health_check' => 'healthy'],
            ]);
        });

    $calculator->shouldReceive('calculate')
        ->once()
        ->with(Mockery::type(Server::class));

    $job->handle($runner, $calculator, app(AuditLogger::class));

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->first();

    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(VerificationRunStatus::PASSED);
});

it('records run lifecycle: QUEUED → RUNNING → PASSED/FAILED with rto_seconds', function (): void {
    [$server, , $backup, $application] = jobCreateServerFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $calculator = makeCalculator();

    $job = new RunVerificationNowJob($server->id);
    $job->handle($runner, $calculator, app(AuditLogger::class));

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->first();

    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->rto_seconds)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['health_check'])->toBe('healthy');
});

it('invokes RecoveryScoreCalculator and persists a refreshed RecoveryScore', function (): void {
    [$server, , $backup, $application] = jobCreateServerFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $calculator = makeCalculator();

    $job = new RunVerificationNowJob($server->id);
    $job->handle($runner, $calculator, app(AuditLogger::class));

    $score = RecoveryScore::where('server_id', $server->id)->latest()->first();

    expect($score)->not->toBeNull()
        ->and($score->total)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($score->calculated_at)->not->toBeNull();
});

it('concurrency guard: no-op when RESTORE_TEST already QUEUED', function (): void {
    [$server] = jobCreateServerFixtures();

    // Pre-create a QUEUED run
    $existingRun = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $job = new RunVerificationNowJob($server->id);
    $runner = Mockery::mock(RestoreTestRunner::class);
    $calculator = Mockery::mock(RecoveryScoreCalculator::class);

    // Neither should be called
    $runner->shouldReceive('run')->never();
    $calculator->shouldReceive('calculate')->never();

    $job->handle($runner, $calculator, app(AuditLogger::class));

    // No new run created
    $runs = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->count();

    expect($runs)->toBe(1)
        ->and($existingRun->fresh()->status)->toBe(VerificationRunStatus::QUEUED);
});

it('concurrency guard: no-op when RESTORE_TEST already RUNNING', function (): void {
    [$server] = jobCreateServerFixtures();

    // Pre-create a RUNNING run
    $existingRun = VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
    ]);

    $job = new RunVerificationNowJob($server->id);
    $runner = Mockery::mock(RestoreTestRunner::class);
    $calculator = Mockery::mock(RecoveryScoreCalculator::class);

    // Neither should be called
    $runner->shouldReceive('run')->never();
    $calculator->shouldReceive('calculate')->never();

    $job->handle($runner, $calculator, app(AuditLogger::class));

    // No new run created
    $runs = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->count();

    expect($runs)->toBe(1)
        ->and($existingRun->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('exception safety: marks run FAILED with completed_at and rethrows', function (): void {
    [$server] = jobCreateServerFixtures();

    $job = new RunVerificationNowJob($server->id);

    $runner = Mockery::mock(RestoreTestRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('runner exploded'));

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldReceive('calculate')->never();

    expect(fn () => $job->handle($runner, $calculator, app(AuditLogger::class)))->toThrow(RuntimeException::class, 'runner exploded');

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->first();

    expect($run)->not->toBeNull()
        ->and($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull();
});

it('fail loudly when server does not exist', function (): void {
    $job = new RunVerificationNowJob(999999);

    $runner = Mockery::mock(RestoreTestRunner::class);
    $calculator = Mockery::mock(RecoveryScoreCalculator::class);

    expect(fn () => $job->handle($runner, $calculator, app(AuditLogger::class)))->toThrow(ModelNotFoundException::class);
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
    [$server] = jobCreateServerFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    $calculator = Mockery::mock(RecoveryScoreCalculator::class);
    $calculator->shouldReceive('calculate')
        ->once()
        ->andThrow(new RuntimeException('score calculation exploded'));

    $job = new RunVerificationNowJob($server->id);

    expect(fn () => $job->handle($runner, $calculator, app(AuditLogger::class)))
        ->toThrow(RuntimeException::class, 'score calculation exploded');

    $run = VerificationRun::where('server_id', $server->id)
        ->where('kind', VerificationRunKind::RESTORE_TEST)
        ->sole();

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
