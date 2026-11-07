<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Verification\IntegrityRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationRunLifecycle;
use Tests\Support\ResticCheckFixtures;

/**
 * Feature tests for IntegrityRunner — the INTEGRITY verification kind.
 *
 * Follows the exact-command-dispatch stub pattern from RestoreTestRunnerTest:
 * a canned Mockery ServerExecutor feeds a REAL ResticWrapper, so the tests
 * exercise the whole restic-check command surface (cache dir, container launch,
 * poll, logs, cleanup) plus the VerificationRun row lifecycle.
 *
 * Failure mapping is split by class, and both paths are covered here:
 *   - a legitimate failed repository check is a RESULT (the wrapper returns
 *     ResticCheckResult with passed=false) → FAILED run with packs_missing;
 *   - an operator failure (launch_failed / timed_out) is a THROW that propagates
 *     out of the runner to RunVerificationJob's lifecycle failure path.
 */
beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);
});

/**
 * Canned ServerExecutor for the restic-check container lifecycle.
 *
 * @param  array{check_exit_code?: int, check_logs?: string, check_launch_failed?: bool, check_launch_error?: string}  $overrides
 */
function cannedIntegrityExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): ServerExecutor {
    $exitCode = $overrides['check_exit_code'] ?? 0;
    $logs = $overrides['check_logs'] ?? ResticCheckFixtures::CLEAN;
    $launchFailed = $overrides['check_launch_failed'] ?? false;
    $launchError = $overrides['check_launch_error'] ?? 'docker: Error response from daemon: pull access denied';

    // Image preflight defaults: inspect succeeds, pull succeeds.
    $imageMissing = false;
    $pullFailed = false;
    $pullError = $launchError;
    foreach ($overrides as $key => $value) {
        $lower = strtolower((string) $key);
        if (str_contains($lower, 'missing') || str_contains($lower, 'inspect_fail') || $lower === 'inspect_exit_code') {
            if ($lower === 'inspect_exit_code') {
                if ((int) $value > 0) {
                    $imageMissing = true;
                }
            } elseif ($value) {
                $imageMissing = true;
            }
        }
        if (str_contains($lower, 'pull') && (str_contains($lower, 'fail') || str_contains($lower, 'error') || str_contains($lower, 'exit_code'))) {
            if (str_contains($lower, 'exit_code')) {
                if ((int) $value > 0) {
                    $pullFailed = true;
                }
            } elseif (is_string($value) && $value !== '') {
                $pullFailed = true;
                $pullError = $value;
            } elseif ($value) {
                $pullFailed = true;
            }
        }
    }

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $exitCode, $logs, $launchFailed, $launchError, $imageMissing, $pullFailed, $pullError): CommandResult {
            $executed[] = $command;

            // docker rm -f stratum-restic-check-* (pre-cleanup / failure / final cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, '');
            }

            // mkdir -p for the restic cache dir
            if (str_contains($command, 'mkdir -p')) {
                return new CommandResult(0, '');
            }

            // docker image inspect preflight
            if (str_contains($command, 'docker image inspect')) {
                if ($imageMissing) {
                    return new CommandResult(1, '', 'No such image: ...');
                }

                return new CommandResult(0, '[]');
            }

            // docker pull preflight
            if (str_contains($command, 'docker pull')) {
                if ($pullFailed) {
                    return new CommandResult(1, '', $pullError);
                }

                return new CommandResult(0, 'pulled');
            }

            // restic check launch
            if (str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restic-check-')) {
                if ($launchFailed) {
                    return new CommandResult(1, '', $launchError);
                }

                return new CommandResult(0, 'check-container-id');
            }

            // docker inspect for the check container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":'.$exitCode.'}');
            }

            // docker logs for the check container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, $logs);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Build a fully wired IntegrityRunner (real wrapper over the canned executor).
 */
function makeIntegrityRunner(Server $server, array &$executed, array $overrides = []): IntegrityRunner
{
    $executor = cannedIntegrityExecutor($server, $executed, $overrides);

    return new IntegrityRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        makeCalculator(),
        app(AuditLogger::class),
    );
}

/**
 * Create standard fixtures: server, destination, COMPLETED backup with snapshot,
 * and a QUEUED INTEGRITY verification run.
 */
function createIntegrityFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    return [$server, $destination, $backup, $run];
}

/**
 * Drive an INTEGRITY run through RunVerificationJob so the adoption guard and
 * the lifecycle failure path are the real ones.
 */
function driveIntegrityThroughJob(VerificationRun $run, IntegrityRunner $integrity): void
{
    (new RunVerificationJob($run->id))->handle(
        Mockery::mock(RestoreTestRunner::class),
        $integrity,
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );
}

/*
|--------------------------------------------------------------------------
| Check-result mapping (the wrapper RETURNS the result — it never throws for a
| legitimately failed repository check).
|--------------------------------------------------------------------------
*/

it('maps a passing check to a PASSED run with the structured payload', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::CLEAN,
        'check_exit_code' => 0,
    ])->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['passed'])->toBeTrue()
        ->and($run->results['checked_at'])->toBeString()
        ->and($run->results['errors'])->toBe(0)
        ->and($run->results['packs_missing'])->toBeArray()->toBeEmpty()
        ->and($run->results['summary'])->toContain('passed');

    // Full --read-data: no subset percent on the check command.
    $checkLaunch = collect($executed)->first(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'check --read-data'));
    expect($checkLaunch)->not->toBeNull()
        ->and($checkLaunch)->not->toContain('--read-data-subset');

    // Check container cleaned up after the run.
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restic-check-')))->not->toBeEmpty();
});

it('maps a failed check result (no throw) to a FAILED run with packs_missing populated', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::DAMAGED,
        'check_exit_code' => 1,
    ])->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['passed'])->toBeFalse()
        ->and($run->results['checked_at'])->toBeString()
        ->and($run->results['errors'])->toBeGreaterThan(0)
        ->and($run->results['packs_missing'])->toBeArray()->not->toBeEmpty()
        ->and($run->results['packs_missing'][0])->toContain('1df04a127a')
        ->and($run->results['summary'])->toContain('failed');
});

it('maps an S3-incident failed check to a FAILED run carrying every damaged pack', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::S3_INCIDENT,
        'check_exit_code' => 1,
    ])->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['passed'])->toBeFalse()
        ->and($run->results['errors'])->toBeGreaterThan(0)
        ->and($run->results['packs_missing'])->toContain('df905a51b5')
        ->and($run->results['packs_missing'])->toContain('aa11bb22cc')
        ->and($run->results['packs_missing'])->toContain('1234567890');
});

it('carries the scrubbed sample error lines on a DAMAGED run results', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::DAMAGED,
        'check_exit_code' => 1,
    ])->run($run);

    $run->refresh();

    expect($run->results['sample_errors'])->toBeArray()->not->toBeEmpty()
        ->and(collect($run->results['sample_errors'])->contains(fn ($l) => str_contains($l, 'Load(')))->toBeTrue();
});

it('FAILED when no completed restorable backup exists', function (): void {
    [$server, , $backup, $run] = createIntegrityFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executed = [];
    makeIntegrityRunner($server, $executed)->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['passed'])->toBeFalse()
        ->and($run->results['packs_missing'])->toBeArray()->toBeEmpty()
        ->and($run->results['summary'])->toContain('No completed restorable backup');

    // No restic check command was ever built.
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'check')))->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Operator failures (the wrapper THROWS) → the job's lifecycle failure path.
|--------------------------------------------------------------------------
*/

it('records a container launch failure through the lifecycle failure path with the error tail', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    $integrity = makeIntegrityRunner($server, $executed, [
        'check_launch_failed' => true,
        'check_launch_error' => 'docker: Error response from daemon: pull access denied',
    ]);

    expect(fn () => driveIntegrityThroughJob($run, $integrity))->toThrow(RuntimeException::class);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['error'])->toContain('pull access denied');
});

it('records a check timeout through the lifecycle failure path with the error tail', function (): void {
    config(['backup.max_run_seconds' => 0]);

    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    $integrity = makeIntegrityRunner($server, $executed);

    expect(fn () => driveIntegrityThroughJob($run, $integrity))->toThrow(RuntimeException::class);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['error'])->toContain('timed out');
});

/*
|--------------------------------------------------------------------------
| Audit rows
|--------------------------------------------------------------------------
*/

it('a PASSED integrity run writes one SUCCESS audit row, attributed to the server owner', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed)->run($run);

    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::SUCCESS)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->resource_type)->toBe(VerificationRun::class)
        ->and($log->resource_id)->toBe($run->id)
        ->and($log->context['passed'])->toBeTrue()
        ->and($log->context['errors'])->toBe(0)
        ->and($log->context['packs_missing_count'])->toBe(0);
});

it('a FAILED integrity run (damaged repo) writes one FAILURE audit row', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::DAMAGED,
        'check_exit_code' => 1,
    ])->run($run);

    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->context['passed'])->toBeFalse()
        ->and($log->context['errors'])->toBeGreaterThan(0)
        ->and($log->context['packs_missing_count'])->toBeGreaterThan(0);
});

/*
|--------------------------------------------------------------------------
| No Recovery Score recalculation for INTEGRITY; RESTORE_TEST still recalculates
|--------------------------------------------------------------------------
*/

it('issues --pull=never on the restic check launch command', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    makeIntegrityRunner($server, $executed)->run($run);

    $checkLaunch = collect($executed)->first(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'check --read-data'));
    expect($checkLaunch)->not->toBeNull()
        ->and($checkLaunch)->toContain('--pull=never');
});

it('fails the run with the operator message when the check image cannot be prepared', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    $integrity = makeIntegrityRunner($server, $executed, [
        'image_missing' => true,
        'pull_failed' => true,
        'pull_error' => 'docker: Error response from daemon: pull access denied',
    ]);

    expect(fn () => driveIntegrityThroughJob($run, $integrity))->toThrow(RuntimeException::class);

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('Failed to prepare restic check image');
});

it('does not recalculate the Recovery Score for an INTEGRITY run through the job', function (): void {
    [$server, , , $run] = createIntegrityFixtures();

    $executed = [];
    driveIntegrityThroughJob($run, makeIntegrityRunner($server, $executed));

    expect($run->refresh()->status)->toBe(VerificationRunStatus::PASSED)
        ->and(RecoveryScore::where('server_id', $server->id)->count())->toBe(0);
});

it('still recalculates the Recovery Score for a RESTORE_TEST run through the job', function (): void {
    [$server] = jobCreateServerFixtures();

    $executed = [];
    app()->instance(RestoreTestRunner::class, jobMakeRunner($server, $executed));

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $integrity = Mockery::mock(IntegrityRunner::class);
    $integrity->shouldNotReceive('run');

    (new RunVerificationJob($run->id))->handle(
        app(RestoreTestRunner::class),
        $integrity,
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect($run->refresh()->status)->toBe(VerificationRunStatus::PASSED)
        ->and(RecoveryScore::where('server_id', $server->id)->count())->toBeGreaterThan(0);
});
