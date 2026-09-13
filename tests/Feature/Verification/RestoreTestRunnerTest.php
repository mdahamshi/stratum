<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\ProxmoxGuestType;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;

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
 * Build a canned ServerExecutor for restore-test operations.
 *
 * Returns the executor. Commands are appended to $executed (passed by reference).
 *
 * @param  array{snapshot_paths?: list<string>, snapshot_logs?: string, health_inspects?: list<array{stdout: string}>, health_timeout?: bool}  $overrides
 */
function cannedRestoreTestExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): ServerExecutor {
    $snapshotPaths = $overrides['snapshot_paths'] ?? ['/srv/jellyfin', '/var/tmp/stratum/1/1/dumps'];
    $snapshotLogs = $overrides['snapshot_logs'] ?? json_encode([['id' => 'abc123', 'paths' => $snapshotPaths]]);

    // Default health inspect sequence: first healthy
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

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Create the standard fixtures: server, destination, COMPLETED backup with
 * snapshot, application with image, and a QUEUED verification run.
 */
function createRestoreTestFixtures(): array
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
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'rto_seconds' => null,
    ]);

    return [$server, $destination, $backup, $application, $run];
}

function makeRestoreTestRunner(Server $server, array &$executed, array $overrides = []): RestoreTestRunner
{
    $executor = cannedRestoreTestExecutor($server, $executed, $overrides);

    return new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
    );
}

it('happy path: PASSED with rto_seconds when container is healthy', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->rto_seconds)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['health_check'])->toBe('healthy');

    // Scratch container launched with application image
    $runCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'stratum-restore-test-'));
    expect($runCmds)->toHaveCount(1);
    expect($runCmds->first())->toContain('lscr.io/linuxserver/jellyfin:latest');

    // docker rm -f ran for scratch container (pre-cleanup + final cleanup)
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('FAILED when container is unhealthy', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy');

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
});

it('FAILED on timeout', function (): void {
    config(['verification.health_check_timeout_seconds' => 1]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed, ['health_timeout' => true]);
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('timeout');

    // Container still removed
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds)->toHaveCount(2);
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
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('exited');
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
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('exited');
});

it('FAILED when no completed backup exists', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->run($run);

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
    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No application with image');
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

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
    );

    $runner->run($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED);
});

it('RESTORE_SAFETY recorded only when an escalated advisory exists', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // No advisory → no RESTORE_SAFETY run
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->run($run);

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
    $runner2->run($run2);

    $safetyRuns2 = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->getKey())
        ->count();
    expect($safetyRuns2)->toBe(1);

    $advisory->refresh();
    expect($advisory->last_restore_safety_result_id)->not->toBeNull();
});

it('container removed on every path: healthy, unhealthy, timeout', function (): void {
    config(['verification.health_check_timeout_seconds' => 300]);
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Test healthy path
    $executed = [];
    $runner = makeRestoreTestRunner($server, $executed);
    $runner->run($run);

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
    $runner2->run($run2);

    $rmCmds2 = collect($executed2)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds2)->toHaveCount(2);

    // Test timeout path
    config(['verification.health_check_timeout_seconds' => 1]);
    [$server3, , $backup3, $application3, $run3] = createRestoreTestFixtures();
    $executed3 = [];
    $runner3 = makeRestoreTestRunner($server3, $executed3, ['health_timeout' => true]);
    $runner3->run($run3);

    $rmCmds3 = collect($executed3)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restore-test-'));
    expect($rmCmds3)->toHaveCount(2);
});
