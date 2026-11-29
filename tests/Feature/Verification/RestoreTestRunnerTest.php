<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\MountType;
use App\Enums\ProxmoxGuestType;
use App\Enums\RestoreTestFailureClass;
use App\Enums\Tier;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\VerificationCadence;
use Carbon\Carbon;

/**
 * Feature tests for RestoreTestRunner.
 *
 * Follows the exact-command-dispatch stub pattern from RestoreRunnerTest.
 * Asserts the full expected command sequence for a verified restore test:
 * restic snapshots → restore → docker run scratch → inspect health → rm,
 * plus the VerificationRun row lifecycle and restore-safety integration.
 */
beforeEach(function (): void {
    // Override backup poll interval to near-zero so ResticWrapper's internal
    // poll loops (snapshots probe + restore) don't sleep 5s per iteration.
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);
});

/**
 * Alias for the shared executor helper in Pest.php.
 * Kept for backward compatibility with existing test calls.
 */
function cannedRestoreTestExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): ServerExecutor {
    return jobCannedRestoreTestExecutor($server, $executed, $overrides);
}

/**
 * Alias for the shared runner factory in Pest.php.
 * Kept for backward compatibility with existing test calls.
 */
function makeRestoreTestRunner(Server $server, array &$executed, array $overrides = []): RestoreTestRunner
{
    return jobMakeRunner($server, $executed, $overrides);
}

it('happy path: PASSED with rto_seconds when container is healthy', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->rto_seconds)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['health_check'])->toBe('healthy')
        ->and($run->results)->not->toHaveKey('failure');

    // Scratch container launched with application image
    $runCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmds)->toHaveCount(1);
    expect($runCmds->first())->toContain('lscr.io/linuxserver/jellyfin:latest');

    // docker rm -f ran for scratch container (pre-cleanup + final cleanup)
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('FAILED with oom_killed message when health log contains OOM signature', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    config(['restore.scratch_memory_limit' => '2g']);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy","Log":[{"Output":"OCI runtime exec failed: ... setns process: signal: killed"}]}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('unhealthy')
        ->and($child->error)->toContain('oom_killed')
        ->and($child->error)->toContain('2g')
        ->and($child->error)->toContain('restore.scratch_memory_limit');
});

it('FAILED with oom_killed message when OOMKilled is true', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    config(['restore.scratch_memory_limit' => '2g']);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"OOMKilled":true,"Health":{"Status":"unhealthy","Log":[{"Output":"health check failed"}]}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('unhealthy')
        ->and($child->error)->toContain('oom_killed')
        ->and($child->error)->toContain('2g')
        ->and($child->error)->toContain('restore.scratch_memory_limit');
});

it('FAILED when container is unhealthy', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy","Log":[{"Output":"health check failed: connection refused"}]}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('unhealthy')
        ->and($child->error)->not->toBeEmpty()
        ->and($child->error)->toContain('unhealthy')
        ->and($child->error)->toContain('health check failed: connection refused');

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('appends captured container logs to error on single-container failure', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy","Log":[{"Output":"health check failed: connection refused"}]}}'],
        ],
        'scratch_logs' => "ERROR: database connection failed\n  at /app/src/Database.php:42\n  Caused by: PASSWORD=secret123\n  Connecting to postgres://admin:password123@db.example.com:5432/mydb\n",
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->health_check)->toBe('unhealthy')
        ->and($child->error)->not->toBeEmpty()
        ->and($child->error)->toContain('--- Container logs (last 200 lines, redacted) ---')
        ->and($child->error)->toContain('ERROR: database connection failed')
        // Secrets should be redacted in captured logs
        ->and($child->error)->not->toContain('secret123')
        ->and($child->error)->not->toContain('password123')
        ->and($child->error)->toContain('PASSWORD=***')
        ->and($child->error)->toContain('postgres://***:***@db.example.com');

    // Verify the log capture command was executed
    $logCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker logs --tail 200') && str_contains($c, 'stratum-restore-test-'));
    expect($logCmds)->toHaveCount(1);

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('records Readiness failure_class when the scratch container is unhealthy', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy","Log":[{"Output":"health check failed: connection refused"}]}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    $child = $run->applications()->orderBy('id')->first();

    expect($child->failure_class)->toBe(RestoreTestFailureClass::Readiness);
});

it('PASSED on timeout with container still running (no HEALTHCHECK)', function (): void {
    config(['verification.health_check_timeout_seconds' => 1]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['health_timeout' => true]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and($run->results)->not->toHaveKey('error')
        ->and($child->health_check)->toBe('timeout');

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('FAILED on timeout with container health stuck in starting', function (): void {
    config(['verification.health_check_timeout_seconds' => 1]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['health_starting_timeout' => true]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->health_check)->toBe('timeout')
        ->and($child->error)->toStartWith('readiness_timeout:')
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::Readiness);
});

it('FAILED when no HEALTHCHECK and container exits non-zero', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":false,"ExitCode":1}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('exited')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('exited')
        ->and($child->error)->not->toBeEmpty()
        ->and($child->error)->toContain('1')
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::ContainerStart)
        ->and($run->results['failure']['class'])->toBe('container_start')
        ->and($run->results['failure']['label'])->toBe('Container startup failure')
        ->and($run->results['failure']['retryable'])->toBeFalse()
        ->and($run->results['failure']['application'])->toBe($child->application_name);
});

it('derives the boot-time package-install hint for a StackReadiness failure whose child logs match the signature', function (): void {
    [$server, , , , $run] = createRestoreTestFixtures();

    $stack = VerificationRunStack::create([
        'verification_run_id' => $run->id,
        'stack_key' => hash('sha256', "paperless\0/opt/paperless"),
        'display_name' => 'paperless',
        'status' => VerificationRunApplicationStatus::FAILED,
        'failure_class' => RestoreTestFailureClass::StackReadiness,
        'error' => 'service paperless did not reach healthy state',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'verification_run_stack_id' => $stack->id,
        'application_name' => 'paperless',
        'status' => VerificationRunApplicationStatus::FAILED,
        'failure_class' => RestoreTestFailureClass::StackReadiness,
        'error' => "paperless-1  | E: Unable to locate package tesseract-ocr-heb\npaperless-1  | Package not found: ara",
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);

    (new ReflectionMethod(RestoreTestRunner::class, 'syncFailureSummary'))->invoke($runner, $run);

    $run->refresh();

    expect($run->results['failure']['class'])->toBe('stack_readiness')
        ->and($run->results['failure']['hint'])->toBe('A service installs packages from the network at boot; the isolated restore network blocks this. Bake the packages into the image or drop the boot-time install, then retry.');
});

it('derives the generic StackReadiness hint when the child logs lack the boot-time install signature', function (): void {
    [$server, , , , $run] = createRestoreTestFixtures();

    $stack = VerificationRunStack::create([
        'verification_run_id' => $run->id,
        'stack_key' => hash('sha256', "paperless\0/opt/paperless"),
        'display_name' => 'paperless',
        'status' => VerificationRunApplicationStatus::FAILED,
        'failure_class' => RestoreTestFailureClass::StackReadiness,
        'error' => 'service paperless did not reach healthy state',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'verification_run_stack_id' => $stack->id,
        'application_name' => 'paperless',
        'status' => VerificationRunApplicationStatus::FAILED,
        'failure_class' => RestoreTestFailureClass::StackReadiness,
        'error' => 'service paperless did not reach healthy state: healthcheck still starting',
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);

    (new ReflectionMethod(RestoreTestRunner::class, 'syncFailureSummary'))->invoke($runner, $run);

    $run->refresh();

    expect($run->results['failure']['class'])->toBe('stack_readiness')
        ->and($run->results['failure']['hint'])->toBe('Review the unhealthy service logs and its healthcheck, then retry.');
});

it('FAILED with readiness_exit when the scratch container exits 0 before its health check passes', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":false,"ExitCode":0,"Health":{"Status":"starting"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->health_check)->toBe('starting')
        ->and($child->error)->toStartWith('readiness_exit:')
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::Readiness);
});

it('FAILED when scratch container fails to launch', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'scratch_launch_stderr' => 'docker: Error response from daemon: boom',
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('launch_failed')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('launch_failed')
        ->and($child->error)->not->toBeEmpty()
        ->and($child->error)->toContain('boom')
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::ContainerCreate);
});

it('FAILED when scratch container launch times out', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'scratch_launch_timeout' => true,
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('launch_timed_out')
        ->and($run->results['error'])->toContain('Failed applications')
        ->and($child->health_check)->toBe('launch_timed_out')
        ->and($child->error)->not->toBeEmpty()
        ->and($child->error)->toStartWith('launch_timed_out:')
        ->and($child->error)->not->toContain('SSH command timed out');
});

it('PASSED when no HEALTHCHECK and container exits 0', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":false,"ExitCode":0}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and($child->health_check)->toBe('exited');
});

it('FAILED when no completed backup exists', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No completed restorable backup');

    // No scratch container commands should appear
    $scratchCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'stratum-restore-test-'));
    expect($scratchCmds)->toHaveCount(0);
});

it('FAILED when no application with image exists', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $application->update(['image' => null]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No application with image found on server');
});

it('restic restore errors propagate as FAILED', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // docker rm -f for any container
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            // df -Pk free-space probe
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snap-container-id');
            }

            // docker inspect for snapshots container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, json_encode([['id' => 'abc123', 'paths' => ['/srv/jellyfin']]]));
            }

            // restic restore launch — FAIL
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore') && str_contains($command, '--target')) {
                return new CommandResult(1, '', 'permission denied');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $fakeRootTree),
        new RestoreTreeRetention($executor, $fakeRootTree),
        app(AuditLogger::class),
        new RecoveryScoreCalculator(app(VerificationCadence::class)),
        new RestoreTestSubjectSelector,
        rootTree: $fakeRootTree,
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $child = $run->applications()->orderBy('id')->first();
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::Restore)
        ->and($run->results['failure']['class'])->toBe('restore');
});

it('records Connect failure_class when snapshotPaths connection fails', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_connection_failure' => true,
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::Connect)
        ->and($run->results['failure']['class'])->toBe('connect');
});

it('records Connect failure_class when scratch launch connection fails', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'scratch_launch_connection_failure' => true,
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    $child = $run->applications()->orderBy('id')->first();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($child->failure_class)->toBe(RestoreTestFailureClass::Connect);
});

it('RESTORE_SAFETY recorded only when an escalated advisory exists', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // No advisory → no RESTORE_SAFETY run
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $safetyRuns = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->getKey())
        ->count();
    expect($safetyRuns)->toBe(0);

    // Create an escalated advisory
    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
    ]);

    $executed2 = [];
    $run2 = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner2 = makeRestoreTestRunner($server, $executed2);
    runShippedRestoreTest($runner2, $run2);

    $safetyRuns2 = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->getKey())
        ->count();
    expect($safetyRuns2)->toBe(1);

    $advisory->refresh();
    expect($advisory->last_restore_safety_result_id)->not->toBeNull();
});

it('records no RESTORE_SAFETY run and updates no advisory FK for a stale-only server', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::STALE,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $safetyRuns = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->getKey())
        ->count();
    expect($safetyRuns)->toBe(0);

    $advisory->refresh();
    expect($advisory->last_restore_safety_result_id)->toBeNull();
});

it('records the RESTORE_SAFETY run against the active advisory when stale and active coexist', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Stale advisory created first (lower id) to ensure selection skips it
    $staleStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache-stale',
    ]);
    $staleAdvisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $staleStorage->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::STALE,
    ]);

    $activeStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache-active',
    ]);
    $activeAdvisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $activeStorage->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $safetyRuns = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->getKey())
        ->count();
    expect($safetyRuns)->toBe(1);

    $activeAdvisory->refresh();
    $staleAdvisory->refresh();
    expect($activeAdvisory->last_restore_safety_result_id)->not->toBeNull()
        ->and($staleAdvisory->last_restore_safety_result_id)->toBeNull();
});

it('advances a USER_CONFIRMED_RUN advisory to RESTORE_VERIFIED after a passing safety run and keeps the FK', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $advisory->refresh();
    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::RESTORE_VERIFIED)
        ->and($advisory->last_restore_safety_result_id)->not->toBeNull();
});

it('keeps a SCRIPT_GENERATED advisory status after a passing safety run while setting the FK', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $advisory->refresh();
    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
        ->and($advisory->last_restore_safety_result_id)->not->toBeNull();
});

it('leaves the advisory status unchanged on a failing safety run while recording the FK', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $advisory->refresh();
    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN)
        ->and($advisory->last_restore_safety_result_id)->not->toBeNull();
});

it('container removed on every path: healthy, unhealthy, timeout', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Test healthy path
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2); // pre-cleanup + final cleanup

    // Test unhealthy path
    [$server2, , $backup2, $application2, $run2] = createRestoreTestFixtures();
    $executed2 = [];
    $runner2 = makeRestoreTestRunner($server2, $executed2, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner2, $run2);

    $rmCmds2 = collect($executed2)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds2)->toHaveCount(2);

    // Test timeout path
    config(['verification.health_check_timeout_seconds' => 1]);
    [$server3, , $backup3, $application3, $run3] = createRestoreTestFixtures();
    $executed3 = [];
    $runner3 = makeRestoreTestRunner($server3, $executed3, ['health_timeout' => true]);
    runShippedRestoreTest($runner3, $run3);

    $rmCmds3 = collect($executed3)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds3)->toHaveCount(2);
});

/*
|--------------------------------------------------------------------------
| Scratch tree cleanup + retention (16i)
|--------------------------------------------------------------------------
*/

it('removes the scratch target after a PASSED run', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::PASSED);

    $target = "/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";
    $removals = collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'));

    // Exactly one removal, and it is this run's own scratch tree
    expect($removals)->toHaveCount(1)
        ->and($removals->first())->toBe("docker run --rm -v '".dirname($target)."':'".dirname($target)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$target}'");
});

it('retains the scratch target on FAILED per retention config', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , , , $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED);

    // The default retention window is non-zero, so the failed tree is kept
    // for inspection — and the container is still removed.
    expect((int) config('restore.scratch_failed_retention_days'))->toBeGreaterThan(0)
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm')))->toHaveCount(0)
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-')))->toHaveCount(2);
});

it('removes the scratch target on FAILED when retention is zero', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_failed_retention_days' => 0,
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED);

    $target = "/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";
    expect(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all())
        ->toBe(["docker run --rm -v '".dirname($target)."':'".dirname($target)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$target}'"]);
});

it('removes the scratch target on health timeout when retention is zero', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 1,
        'restore.scratch_failed_retention_days' => 0,
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['health_timeout' => true]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();
    $child = $run->applications()->orderBy('id')->first();
    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and($child->health_check)->toBe('timeout');

    $target = "/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";
    expect(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all())
        ->toBe(["docker run --rm -v '".dirname($target)."':'".dirname($target)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$target}'"]);
});

it('sweeps expired scratch trees left by earlier runs', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , , , $run] = createRestoreTestFixtures();

    $expired = "/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/12";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'sweep_listing' => $expired."\n",
    ]);
    runShippedRestoreTest($runner, $run);

    $find = collect($executed)->first(fn ($c) => str_starts_with($c, 'find '));

    expect($find)->toBeString()
        ->and($find)->toStartWith("find '/var/tmp/stratum/restores/scratch-test/{$server->getKey()}'")
        ->and($find)->toContain('-mtime +'.config('restore.scratch_failed_retention_days'))
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->all())
        ->toContain("docker run --rm -v '".dirname($expired)."':'".dirname($expired)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$expired}'");
});

/*
|--------------------------------------------------------------------------
| Scratch container isolation (16i)
|--------------------------------------------------------------------------
*/

it('launches the scratch container with network isolation and resource caps', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->not->toBeNull()
        ->and($launch)->toContain('--network none')
        ->and($launch)->toContain('--memory 1g')
        ->and($launch)->toContain('--cpus 1.0');

    $target = "/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";
    expect($launch)->toContain("-v '{$target}':'{$target}'")
        ->and($launch)->toContain('--pull=never')
        ->and($launch)->toEndWith("'lscr.io/linuxserver/jellyfin:latest'");
});

it('honours configured scratch network and caps', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_network' => 'bridge',
        'restore.scratch_memory_limit' => '1g',
        'restore.scratch_cpu_limit' => '2.5',
    ]);
    [$server, , , , $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->toContain('--network bridge')
        ->and($launch)->toContain('--memory 1g')
        ->and($launch)->toContain('--cpus 2.5');
});

it('falls back to the default caps when a configured value is not a docker flag value', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_memory_limit' => '512m; touch /tmp/pwned',
        'restore.scratch_cpu_limit' => 'all of them',
    ]);
    [$server, , , , $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->toContain('--memory 1g')
        ->and($launch)->toContain('--cpus 1.0')
        ->and($launch)->not->toContain('pwned');
});

it('falls back to 1g when the config value is invalid', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_memory_limit' => '512m; touch /tmp/pwned',
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->toContain('--memory 1g')
        ->and($launch)->not->toContain('pwned');
});

it('launches with --memory 768m from a valid non-default restore.scratch_memory_limit', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_memory_limit' => '768m',
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->not->toBeNull()
        ->and($launch)->toContain('--memory 768m')
        ->and($launch)->not->toContain('--memory 1g');
});

it('falls back to 1g when restore.scratch_memory_limit is 0', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_memory_limit' => '0',
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->not->toBeNull()
        ->and($launch)->toContain('--memory 1g');
});

it('falls back to 1g when restore.scratch_memory_limit is 0g', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'restore.scratch_memory_limit' => '0g',
    ]);
    [$server, , , $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->not->toBeNull()
        ->and($launch)->toContain('--memory 1g');
});

/*
|--------------------------------------------------------------------------
| Pre-restore disk-space guard (16i)
|--------------------------------------------------------------------------
*/

it('aborts before the restore when the scratch base dir lacks space', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , $backup, , $run] = createRestoreTestFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 10 * 1024 ** 3]]]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['free_bytes' => 1024 ** 3]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('Insufficient disk space')
        ->and($run->results['disk_space']['sufficient'])->toBeFalse()
        ->and($run->results['disk_space']['free_bytes'])->toBe(1024 ** 3)
        ->and($run->results['disk_space']['required_bytes'])
        ->toBe(10 * 1024 ** 3 + (int) config('restore.scratch_min_free_bytes'));

    // Nothing was written to the host: no restore, no scratch container
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d')))->toHaveCount(0)
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, '--target')))->toHaveCount(0);
});

it('runs the restore when the scratch base dir has enough space', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , $backup, , $run] = createRestoreTestFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 10 * 1024 ** 3]]]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['free_bytes' => 20 * 1024 ** 3]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['disk_space']['sufficient'])->toBeTrue()
        ->and($run->results['disk_space']['free_bytes'])->toBe(20 * 1024 ** 3)
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, '--target')))->toHaveCount(1);
});

it('does not block the run when the free-space probe cannot be read', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , $backup, , $run] = createRestoreTestFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 10 * 1024 ** 3]]]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['free_bytes' => null]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // df failed → "cannot prove there is room" is not "there is no room"
    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['disk_space']['free_bytes'])->toBeNull()
        ->and($run->results['disk_space']['sufficient'])->toBeTrue()
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, '--target')))->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| Job-outcome audit entries (16l)
|--------------------------------------------------------------------------
|
| Drives the real RestoreTestRunner with the canned executor, then reads the
| audit row the run produced. Three terminal paths exist (health result,
| the fail() helper, and the catch) — each must write exactly one row.
|
*/

it('a PASSED verification run writes one SUCCESS audit row, attributed to the server owner', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::SUCCESS)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->resource_type)->toBe(VerificationRun::class)
        ->and($log->resource_id)->toBe($run->id)
        ->and($log->resource_label)->toBe("Verification run #{$run->id} for {$server->name}")
        ->and($log->context['verification_run_id'])->toBe($run->id)
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['health_check'])->toBe('healthy');
});

it('an unhealthy scratch container writes one FAILURE audit row from the health-result path', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->resource_type)->toBe(VerificationRun::class)
        ->and($log->resource_id)->toBe($run->id)
        ->and($log->context['health_check'])->toBe('unhealthy');
});

it('a run rejected before the restore writes one FAILURE audit row from the fail() path', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);
    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->resource_id)->toBe($run->id)
        ->and($log->context['error'])->toBe('No completed restorable backup found');
});

/*
|--------------------------------------------------------------------------
| Nulls-last ordering for backup selection (GF-28b / AUD-07-02)
|--------------------------------------------------------------------------
|
| The shipped RestoreTestRunner backup selection selects the latest COMPLETED backup with a
| snapshot_id via RecoveryScoreCalculator::latestCompletedBackup($server, true).
| That method orders by 'completed_at desc nulls last, id desc' so that a
| RUNNING backup (NULL completed_at) never wins over a COMPLETED one on Postgres.
| This test drives the real runner end-to-end and asserts the selected
| snapshot_id comes from the correct backup.
*/
it('selects the correct backup with nulls-last ordering: newer COMPLETED wins over older COMPLETED and RUNNING NULL', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'runtime_env' => ['PUID=1000', 'PGID=1000', 'TZ=Etc/UTC'],
    ]);

    // Older COMPLETED backup (should NOT be selected)
    $olderBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subMinutes(55),
        'snapshot_id' => 'snap-older',
        'manifest' => ['snapshot' => ['snapshot_id' => 'snap-older', 'paths' => ['/srv/jellyfin']]],
    ]);

    // Newer COMPLETED backup (should BE selected - nulls-last winner)
    $newerBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subMinutes(10),
        'snapshot_id' => 'snap-newer',
        'manifest' => ['snapshot' => ['snapshot_id' => 'snap-newer', 'paths' => ['/srv/jellyfin']]],
    ]);

    // RUNNING backup with NULL completed_at (should sort LAST with nulls-last, never win)
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'completed_at' => null,
        'snapshot_id' => 'snap-running',
        'manifest' => ['snapshot' => null],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // The executor must return snapshot logs matching the backup that SHOULD be selected
    // (the newer COMPLETED one with snapshot_id = 'snap-newer')
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_logs' => json_encode([['id' => 'snap-newer', 'paths' => ['/srv/jellyfin']]]),
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // The run should pass and the results should reflect the selected backup
    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['disk_space']['sufficient'])->toBeTrue();

    // Verify the restic restore was called with the correct snapshot_id (snap-newer)
    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
    expect($restoreCmds)->toHaveCount(1);
    expect($restoreCmds->first())->toContain('snap-newer');
});

it('selects the older COMPLETED backup when the newer COMPLETED has no snapshot_id', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'runtime_env' => ['PUID=1000', 'PGID=1000', 'TZ=Etc/UTC'],
    ]);

    // Newer COMPLETED backup WITHOUT snapshot_id (should be skipped due to restorableOnly=true)
    $newerNoSnapshot = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subMinutes(10),
        'snapshot_id' => null,
        'manifest' => ['snapshot' => null],
    ]);

    // Older COMPLETED backup WITH snapshot_id (should BE selected)
    $olderWithSnapshot = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subMinutes(55),
        'snapshot_id' => 'snap-older-restorable',
        'manifest' => ['snapshot' => ['snapshot_id' => 'snap-older-restorable', 'paths' => ['/srv/jellyfin']]],
    ]);

    // RUNNING backup with NULL completed_at (should sort LAST)
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'completed_at' => null,
        'snapshot_id' => 'snap-running',
        'manifest' => ['snapshot' => null],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // Executor returns logs for the backup that SHOULD be selected (older with snapshot)
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_logs' => json_encode([['id' => 'snap-older-restorable', 'paths' => ['/srv/jellyfin']]]),
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);

    // Verify the restic restore was called with the correct snapshot_id (snap-older-restorable)
    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
    expect($restoreCmds)->toHaveCount(1);
    expect($restoreCmds->first())->toContain('snap-older-restorable');
});

/*
|--------------------------------------------------------------------------
| Owning-app subject selection and boot shape (new behavior)
|--------------------------------------------------------------------------
*/

it('selects the owning app by largest PERSISTENT docker-volume storage item, not first()', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);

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

    // First application (would be selected by old first() logic)
    $firstApp = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'container_name' => 'jellyfin',
        'runtime_env' => ['PUID=1000', 'PGID=1000', 'TZ=Etc/UTC'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApp->id,
        'name' => 'jellyfin-config',
        'mount_path' => '/config',
        'host_path' => '/var/lib/docker/volumes/jellyfin-config/_data',
        'docker_volume_name' => 'jellyfin-config',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 100 * 1024 * 1024, // 100MB
    ]);
    Classification::factory()->create([
        'storage_item_id' => StorageItem::latest('id')->first()->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    // Second application (Postgres) - owns the LARGEST PERSISTENT docker-volume item
    $postgresApp = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'postgres:16',
        'container_name' => 'coolify-db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);
    $pgStorageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $postgresApp->id,
        'name' => 'coolify-db',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/coolify-db/_data',
        'docker_volume_name' => 'coolify-db',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 10 * 1024 * 1024 * 1024, // 10GB - largest
    ]);
    Classification::factory()->create([
        'storage_item_id' => $pgStorageItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: postgresql:/var/lib/postgresql/data',
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'rto_seconds' => null,
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => ['/srv/jellyfin', '/var/lib/postgresql/data', '/var/tmp/stratum/1/1/dumps'],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);

    // The scratch container should use the Postgres image, not the first app's image
    $runCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmds)->toHaveCount(2);
    expect($runCmds->first())->toContain('postgres:16');
    expect($runCmds->first())->not->toContain('lscr.io/linuxserver/jellyfin:latest');
});

it('boot command carries captured env from application record and host_path-to-mount_path volume mapping', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Update the application with additional env vars for this test
    $application->update([
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data', 'CUSTOM_VAR=test'],
    ]);

    // Add another storage item with host_path for the same app
    $storageItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-cache',
        'mount_path' => '/cache',
        'host_path' => '/var/lib/docker/volumes/jellyfin-cache/_data',
        'docker_volume_name' => 'jellyfin-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 500 * 1024 * 1024, // 500MB
    ]);
    Classification::factory()->create([
        'storage_item_id' => $storageItem2->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache',
    ]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => ['/srv/jellyfin', '/var/lib/postgresql/data', '/cache', '/var/tmp/stratum/1/1/dumps'],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmd)->not->toBeNull();

    // Check that env vars from captured runtime_env are passed as -e flags
    expect($runCmd)->toContain('-e \'POSTGRES_PASSWORD=secret\'');
    expect($runCmd)->toContain('-e \'PGDATA=/var/lib/postgresql/data\'');
    expect($runCmd)->toContain('-e \'CUSTOM_VAR=test\'');

    // Check that volume mounts for storage items with host_path in restored tree are present
    // The restored tree includes /var/lib/postgresql/data and /cache (from snapshot_paths)
    expect($runCmd)->toContain("-v '/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}/var/lib/docker/volumes/jellyfin-db/_data':'/var/lib/postgresql/data'");

    // The cache volume should also be mounted since its mount_path /cache is in snapshot_paths
    expect($runCmd)->toContain("-v '/var/tmp/stratum/restores/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}/var/lib/docker/volumes/jellyfin-cache/_data':'/cache'");

    // Verify no docker inspect for container env was issued
    $envInspectCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '.Config.Env'));
    expect($envInspectCmds)->toHaveCount(0);
});

it('unhealthy container still fails', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy');

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('missing captured runtime environment fails with explicit message', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // The fixture creates an app with a name and runtime_env
    // Remove the runtime_env to simulate missing captured environment
    $application->update(['runtime_env' => null]);
    $appName = $application->name;

    // Use the canned executor (which no longer expects docker inspect for env)
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain("Owning app {$appName} has no captured runtime environment — run discovery, then re-run the restore test");
});

it('verifyApplication includes matching host_paths and excludes non-matching ones', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Add storage items with host_paths
    $matchingItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-matching',
        'mount_path' => '/data/match',
        'host_path' => '/var/lib/docker/volumes/match/_data',
        'docker_volume_name' => 'match',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $matchingItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $nonMatchingItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-nonmatching',
        'mount_path' => '/data/nomatch',
        'host_path' => '/var/lib/docker/volumes/nomatch/_data',
        'docker_volume_name' => 'nomatch',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $nonMatchingItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => ['/srv/jellyfin', '/var/lib/docker/volumes/match/_data'],
    ]);

    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin', '/var/lib/docker/volumes/match/_data'], false);

    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
    expect($restoreCmds)->toHaveCount(1);
    $restoreCmd = $restoreCmds->first();
    expect($restoreCmd)->toContain('--include');
    expect($restoreCmd)->toContain('/var/lib/docker/volumes/match/_data');
    expect($restoreCmd)->not->toContain('/var/lib/docker/volumes/nomatch/_data');
});

it('verifyApplication falls back to whole snapshot when no host_path matches', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-nomatch',
        'mount_path' => '/data/nomatch',
        'host_path' => '/var/lib/docker/volumes/nomatch/_data',
        'docker_volume_name' => 'nomatch',
        'mount_type' => MountType::VOLUME,
    ]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => ['/srv/jellyfin'],
    ]);

    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin'], false);

    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
    expect($restoreCmds)->toHaveCount(1);
    $restoreCmd = $restoreCmds->first();
    expect($restoreCmd)->not->toContain('--include');
});

it('verifyApplication with checkRestoreSafety false creates no RESTORE_SAFETY run; run() path true creates one when advisory exists', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
    ]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin'], false);

    expect(VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)->count())->toBe(0);

    // Delete the existing in-flight run so we can create a new one
    $run->delete();
    $run2 = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $executed2 = [];
    $runner2 = makeRestoreTestRunner($server, $executed2);
    runShippedRestoreTest($runner2, $run2);

    expect(VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)->count())->toBe(1);
});

it('verifyApplication cleans up container on passed path and on throwing path', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    // Passed path
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin'], false);
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds->count())->toBeGreaterThanOrEqual(1);

    // Throwing path
    $run->delete();
    $executed2 = [];
    $run2 = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $target2 = $base."/scratch-test/{$server->getKey()}/{$run2->getKey()}/{$application->getKey()}";

    // Force a real throw from inside verifyApplication (missing runtime env).
    $throwingApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'container_name' => 'jellyfin',
        'runtime_env' => null,
    ]);

    $runner2 = makeRestoreTestRunner($server, $executed2);
    $thrown = null;
    try {
        $runner2->verifyApplication($server, $run2, $backup, $throwingApplication, $target2, ['/srv/jellyfin'], false);
    } catch (Throwable $e) {
        $thrown = $e;
    }
    expect($thrown)->not->toBeNull();

    $rmCmds2 = collect($executed2)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds2->count())->toBeGreaterThanOrEqual(1);
});

it('verifyApplication include and mount agree when include slice is non-empty', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // A matching item whose host_path is restored (forces a non-empty include slice).
    $matchingItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-matching',
        'mount_path' => '/data/match',
        'host_path' => '/var/lib/docker/volumes/match/_data',
        'docker_volume_name' => 'match',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $matchingItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    // A second matching item, also restored.
    $matchingItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-matching2',
        'mount_path' => '/data/match2',
        'host_path' => '/var/lib/docker/volumes/match2/_data',
        'docker_volume_name' => 'match2',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $matchingItem2->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    // A mount_path-only item: its mount_path matches a restored snapshot path,
    // but its host_path is not restored.
    $mountPathOnlyItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-mountpath-only',
        'mount_path' => '/srv/jellyfin',
        'host_path' => '/var/lib/docker/volumes/mountonly/_data',
        'docker_volume_name' => 'mountonly',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $mountPathOnlyItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    // A non-matching item: appears in neither include nor mount.
    $nonMatchingItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-nonmatching',
        'mount_path' => '/data/nomatch',
        'host_path' => '/var/lib/docker/volumes/nomatch/_data',
        'docker_volume_name' => 'nomatch',
        'mount_type' => MountType::VOLUME,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $nonMatchingItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $snapshotPaths = ['/srv/jellyfin', '/var/lib/docker/volumes/match/_data', '/var/lib/docker/volumes/match2/_data'];

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => $snapshotPaths,
    ]);

    $runner->verifyApplication($server, $run, $backup, $application, $target, $snapshotPaths, false);

    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
    expect($restoreCmds)->toHaveCount(1);
    $restoreCmd = $restoreCmds->first();
    expect($restoreCmd)->toContain('--include');
    expect($restoreCmd)->toContain('/var/lib/docker/volumes/match/_data');
    expect($restoreCmd)->toContain('/var/lib/docker/volumes/match2/_data');
    expect($restoreCmd)->not->toContain('/var/lib/docker/volumes/mountonly/_data');
    expect($restoreCmd)->not->toContain('/var/lib/docker/volumes/nomatch/_data');

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmd)->not->toBeNull();
    expect($runCmd)->toContain("-v '{$target}/var/lib/docker/volumes/match/_data':'/data/match'");
    expect($runCmd)->toContain("-v '{$target}/var/lib/docker/volumes/match2/_data':'/data/match2'");
    expect($runCmd)->not->toContain("{$target}/var/lib/docker/volumes/mountonly/_data");
    expect($runCmd)->not->toContain("{$target}/var/lib/docker/volumes/nomatch/_data");
});

it('verifyApplication prepares the standalone target boundary before the restic restore', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);

    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin'], false);

    $prepIndex = null;
    $restoreIndex = null;
    foreach ($executed as $index => $command) {
        if ($prepIndex === null && str_contains($command, '--entrypoint sh') && str_contains($command, 'chown') && str_contains($command, $target)) {
            $prepIndex = $index;
        }
        if ($restoreIndex === null && str_contains($command, 'restic/restic') && str_contains($command, 'restore') && str_contains($command, '--target')) {
            $restoreIndex = $index;
        }
    }

    expect($prepIndex)->not->toBeNull()
        ->and($restoreIndex)->not->toBeNull()
        ->and($prepIndex)->toBeLessThan($restoreIndex);
});

it('verifyApplication restore heartbeat advances the run updated_at during the restore poll', function (): void {
    Carbon::setTestNow();

    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $before = $run->updated_at;

    Carbon::setTestNow(now()->addHour());

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/var/lib/postgresql/data'], false);

    $run->refresh();
    $after = $run->updated_at;

    expect($after)->not->toEqual($before);

    Carbon::setTestNow();
});

/**
 * Tests for backup manifest image reference in verifyApplication().
 */
it('uses backup manifest digest for single-container docker run command when present', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Add manifest images entry with a digest for the application
    $backup->update([
        'manifest' => array_merge($backup->manifest ?? [], [
            'images' => [
                [
                    'application_id' => $application->id,
                    'container_name' => $application->container_name,
                    'compose_project' => null,
                    'compose_working_dir' => null,
                    'compose_service' => null,
                    'image' => 'lscr.io/linuxserver/jellyfin:latest',
                    'image_digest' => 'lscr.io/linuxserver/jellyfin@sha256:manifest-digest-for-scratch',
                ],
            ],
        ]),
    ]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');
    $target = $base."/scratch-test/{$server->getKey()}/{$run->getKey()}/{$application->getKey()}";

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'snapshot_paths' => ['/srv/jellyfin'],
    ]);

    $runner->verifyApplication($server, $run, $backup, $application, $target, ['/srv/jellyfin'], false);

    // The docker run command should end with the manifest digest, not the application's image
    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmd)->not->toBeNull()
        ->and($runCmd)->toEndWith("'lscr.io/linuxserver/jellyfin@sha256:manifest-digest-for-scratch'");
});

it('labels the scratch container as Stratum-owned with the run id', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, , , , $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));

    expect($launch)->not->toBeNull()
        ->and($launch)->toContain('--label com.stratum.managed=verification')
        ->and($launch)->toContain("--label com.stratum.run='".$run->getKey()."'")
        ->and($launch)->toEndWith("'lscr.io/linuxserver/jellyfin:latest'");
});

it('pre-creates base_dir through RootTree before the df probe', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);

    runShippedRestoreTest($runner, $run);

    $boundaryIndex = null;
    $dfIndex = null;
    foreach ($executed as $i => $cmd) {
        if ($boundaryIndex === null && str_contains($cmd, '--entrypoint sh') && str_contains($cmd, 'mkdir -p') && str_contains($cmd, $base)) {
            $boundaryIndex = $i;
        }
        if ($dfIndex === null && str_contains($cmd, 'df -Pk')) {
            $dfIndex = $i;
        }
    }

    expect($boundaryIndex)->not->toBeNull()
        ->and($dfIndex)->not->toBeNull()
        ->and($boundaryIndex)->toBeLessThan($dfIndex);

    $dfCmd = $executed[$dfIndex];
    expect($dfCmd)->toContain($base);
});

it('quotes the docker run image reference and RUN_LABEL value', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $application->update(['image' => 'evil image; rm -rf /']);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    runShippedRestoreTest($runner, $run);

    $launch = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($launch)->not->toBeNull()
        ->and($launch)->toContain("--label com.stratum.run='".$run->getKey()."'")
        ->and($launch)->toEndWith("'evil image; rm -rf /'");
});
