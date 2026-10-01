<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;

/**
 * Feature tests for RestoreRunner.
 *
 * Follows the exact-command-dispatch stub pattern from BackupRunnerTest.
 * Asserts the full expected command sequence for a restore:
 * snapshots probe → restore launch → poll inspect → logs → cleanup,
 * plus the Restore row lifecycle (COMPLETED / FAILED, never in-place).
 */

/**
 * Build a canned ServerExecutor for restore operations.
 *
 * `$before` lets a test intercept a command before the default matcher runs
 * (return a CommandResult to short-circuit, or null to fall through).
 */
function cannedRestoreExecutor(
    Server $server,
    array $snapshotPaths,
    array &$executed,
    array $overrides = [],
    ?Closure $before = null,
): array {
    $defaults = [
        // docker rm -f cleanup
        'docker_rm' => new CommandResult(0, ''),
        // restic snapshots launch
        'snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'snapshots_logs' => json_encode([['id' => 'abc123', 'paths' => array_values($snapshotPaths)]]),
        // restic restore launch
        'restore_launch' => new CommandResult(0, 'restore-container-id'),
        // docker inspect state (first call running, then stopped)
        'snapshots_state_running' => '{"Running":true,"ExitCode":0}',
        'snapshots_state_stopped' => '{"Running":false,"ExitCode":0}',
        'restore_state_running' => '{"Running":true,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":false,"ExitCode":0}',
        // docker logs
        'snapshots_logs_result' => null, // null → built from snapshots_logs
        'restore_logs' => 'restore finished',
    ];

    $config = array_merge($defaults, $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, $before, &$executed): CommandResult {
            $executed[] = $command;

            if ($before !== null) {
                $response = $before($command);
                if ($response instanceof CommandResult) {
                    return $response;
                }
            }

            // docker rm -f cleanup
            if (str_starts_with($command, 'docker rm -f')) {
                return $config['docker_rm'];
            }

            // rm -rf of a restored tree (retention teardown)
            if (str_starts_with($command, 'rm -rf ')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots abc123 --json')) {
                return $config['snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['snapshots_state_running']);
                }

                return new CommandResult(0, $config['snapshots_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['snapshots_logs_result'] ?? $config['snapshots_logs']);
            }

            // restic restore launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore abc123')) {
                return $config['restore_launch'];
            }

            // docker inspect state for restore container (polling) — first running, then stopped
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-restore-')) {
                static $restorePoll = 0;
                $restorePoll++;
                if ($restorePoll === 1) {
                    return new CommandResult(0, $config['restore_state_running']);
                }

                return new CommandResult(0, $config['restore_state_stopped']);
            }

            // docker logs for restore container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, $config['restore_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return [$executor];
}

/**
 * Create the standard fixtures: server, destination, COMPLETED backup with a
 * snapshot, and a QUEUED restore row.
 */
function createRestorableFixtures(): array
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
        'manifest' => ['db_dumps' => [['status' => 'ok']]],
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'target_path' => null,
    ]);

    return [$server, $destination, $backup, $restore];
}

function makeRestoreRunner(Server $server, array &$executed, array $snapshotPaths, array $overrides = [], ?Closure $before = null): array
{
    [$executor] = cannedRestoreExecutor($server, $snapshotPaths, $executed, $overrides, $before);
    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor), app(AuditLogger::class));

    return [$runner, $executor];
}

/**
 * Build a cross-host canned ServerExecutor that routes commands to the correct
 * server mock based on which server the command targets.
 *
 * Returns [$sourceExecutor, $targetExecutor, $dispatcher] where $dispatcher is
 * the combined executor passed to RestoreRunner.
 */
function cannedCrossHostRestoreExecutor(
    Server $sourceServer,
    Server $targetServer,
    array $snapshotPaths,
    array &$sourceExecuted,
    array &$targetExecuted,
    array $overrides = [],
): array {
    $defaults = [
        'docker_rm' => new CommandResult(0, ''),
        'snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'snapshots_logs' => json_encode([['id' => 'abc123', 'paths' => array_values($snapshotPaths)]]),
        'restore_launch' => new CommandResult(0, 'restore-container-id'),
        'snapshots_state_running' => '{"Running":true,"ExitCode":0}',
        'snapshots_state_stopped' => '{"Running":false,"ExitCode":0}',
        'restore_state_running' => '{"Running":true,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":false,"ExitCode":0}',
        'snapshots_logs_result' => null,
        'restore_logs' => 'restore finished',
    ];

    $config = array_merge($defaults, $overrides);

    // Create separate canned executors for source and target
    [$sourceExecutor] = cannedRestoreExecutor($sourceServer, $snapshotPaths, $sourceExecuted, $overrides);
    [$targetExecutor] = cannedRestoreExecutor($targetServer, $snapshotPaths, $targetExecuted, $overrides);

    // Build a dispatcher that routes commands to the correct executor based on server
    $dispatcher = Mockery::mock(ServerExecutor::class);

    $dispatcher->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($targetServer, &$sourceExecuted, &$targetExecuted, $config): CommandResult {
            // Route to the correct server's executed array
            $isTarget = $srv->is($targetServer);
            if ($isTarget) {
                $executed = &$targetExecuted;
            } else {
                $executed = &$sourceExecuted;
            }

            $executed[] = $command;

            // docker rm -f cleanup
            if (str_starts_with($command, 'docker rm -f')) {
                return $config['docker_rm'];
            }

            // rm -rf of a restored tree (retention teardown)
            if (str_starts_with($command, 'rm -rf ')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots abc123 --json')) {
                return $config['snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['snapshots_state_running']);
                }

                return new CommandResult(0, $config['snapshots_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['snapshots_logs_result'] ?? $config['snapshots_logs']);
            }

            // restic restore launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore abc123')) {
                return $config['restore_launch'];
            }

            // docker inspect state for restore container (polling) — first running, then stopped
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-restore-')) {
                static $restorePoll = 0;
                $restorePoll++;
                if ($restorePoll === 1) {
                    return new CommandResult(0, $config['restore_state_running']);
                }

                return new CommandResult(0, $config['restore_state_stopped']);
            }

            // docker logs for restore container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, $config['restore_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $dispatcher->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class))
        ->andReturnUsing(function ($srv) use ($sourceExecutor, $targetExecutor, $targetServer): void {
            if ($srv->is($targetServer)) {
                $targetExecutor->disconnect($srv);
            } else {
                $sourceExecutor->disconnect($srv);
            }
        });

    return [$sourceExecutor, $targetExecutor, $dispatcher];
}

function makeCrossHostRestoreRunner(
    Server $sourceServer,
    Server $targetServer,
    array &$sourceExecuted,
    array &$targetExecuted,
    array $snapshotPaths,
    array $overrides = []
): array {
    [$sourceExecutor, $targetExecutor, $dispatcher] = cannedCrossHostRestoreExecutor(
        $sourceServer,
        $targetServer,
        $snapshotPaths,
        $sourceExecuted,
        $targetExecuted,
        $overrides
    );
    $runner = new RestoreRunner($dispatcher, new ResticRepository, new ResticWrapper($dispatcher), new RestoreTreeRetention($dispatcher), app(AuditLogger::class));

    return [$runner, $dispatcher];
}

it('buildTargetPath: deterministic fresh path under configurable base dir', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin']);

    expect($runner->buildTargetPath($restore))
        ->toBe("/var/tmp/test-restores/{$server->id}/{$backup->id}/{$restore->id}");
});

it('resolveIncludes: both components restores whole snapshot (empty includes)', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"]);

    expect($runner->resolveIncludes($server, $backup, $restore))->toBe([]);
});

it('resolveIncludes: database-only restores only the dump dir', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->restore_databases = true;
    $restore->restore_persistent = false;

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"]);

    expect($runner->resolveIncludes($server, $backup, $restore))
        ->toBe(["/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"]);
});

it('resolveIncludes: persistent-only excludes the dump dir', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->restore_databases = false;
    $restore->restore_persistent = true;

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"]);

    expect($runner->resolveIncludes($server, $backup, $restore))->toBe(['/srv/jellyfin', '/srv/nzbget']);
});

it('resolveIncludes: neither component selected throws', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->restore_databases = false;
    $restore->restore_persistent = false;

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin']);

    try {
        $runner->resolveIncludes($server, $backup, $restore);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('Select at least one component');
    }
});

it('happy path: restores into fresh target and marks COMPLETED', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
    $runner->run($restore);

    $expectedTarget = "/var/tmp/test-restores/{$server->id}/{$backup->id}/{$restore->id}";

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED)
        ->and($restore->target_path)->toBe($expectedTarget)
        ->and($restore->error)->toBeNull()
        ->and($restore->completed_at)->not->toBeNull();

    // Snapshots probe ran to resolve includes
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'snapshots abc123 --json'))->count())->toBe(1);

    // Restore launched with --target + host bind mount; never in-place
    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restore abc123'))->values();
    expect($restoreCmds)->toHaveCount(1);
    $cmd = $restoreCmds->first();
    expect($cmd)->toContain('restore abc123')
        ->and($cmd)->toContain('--target')
        ->and($cmd)->toContain('--target '.var_export($expectedTarget, true))
        ->and($cmd)->toContain("-v '{$expectedTarget}':'{$expectedTarget}'");

    // Logs (1x) + cleanup rm (2x: pre-cleanup + post cleanup) ran
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker logs') && str_contains($c, 'stratum-restic-restore-'))->count())->toBe(1);
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f stratum-restic-restore-'))->count())->toBe(2);
});

it('include filters follow component selection', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->restore_databases = false;
    $restore->restore_persistent = true;

    $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);

    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);

    $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore abc123'))->values()->first();
    expect($restoreCmd)->toContain("--include '/srv/jellyfin'")
        ->and($restoreCmd)->toContain("--include '/srv/nzbget'")
        ->and($restoreCmd)->not->toContain('/dumps');

    // Database-only inverts the filter
    $restore2 = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => false,
    ]);

    $executed2 = [];
    [$runner2, $executor2] = makeRestoreRunner($server, $executed2, $snapshotPaths);
    $runner2->run($restore2);

    $restoreCmd2 = collect($executed2)->filter(fn ($c) => str_contains($c, 'restore abc123'))->values()->first();
    expect($restoreCmd2)->toContain("--include '/var/tmp/stratum/{$server->id}/{$backup->id}/dumps'")
        ->and($restoreCmd2)->not->toContain("--include '/srv/jellyfin'");
});

/*
|--------------------------------------------------------------------------
| Partial target teardown (16i2)
|--------------------------------------------------------------------------
*/

it('removes the partial target tree after a FAILED restore', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [
        'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
        'restore_logs' => "Fatal: unable to open repo at s3:...\npermission denied\n",
    ]);

    try {
        $runner->run($restore);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Fatal');
    }

    $restore->refresh();
    $target = "/var/tmp/test-restores/{$server->id}/{$backup->id}/{$restore->id}";

    // The shipped retention config is non-zero — a failed restore is still torn
    // down, because a partial tree is never the data the user asked for.
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and(collect($executed)->filter(fn ($c) => str_starts_with($c, 'rm -rf '))->values()->all())
        ->toBe(["rm -rf '{$target}' 2>/dev/null || true"]);
});

it('leaves the target tree in place after a COMPLETED restore', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"]);
    $runner->run($restore);

    $restore->refresh();
    $target = "/var/tmp/test-restores/{$server->id}/{$backup->id}/{$restore->id}";

    // The completed tree IS the user's restored data — nothing removes it.
    expect($restore->status)->toBe(RestoreStatus::COMPLETED)
        ->and($restore->target_path)->toBe($target)
        ->and(collect($executed)->filter(fn ($c) => str_starts_with($c, 'rm -rf ')))->toHaveCount(0);
});

it('non-completed backup: refuses to restore and marks FAILED', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with(Mockery::type(Server::class));

    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor), app(AuditLogger::class));

    try {
        $runner->run($restore);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('not restorable');
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toContain('not restorable');
});

it('backup without snapshot id: refuses and marks FAILED', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['snapshot_id' => null]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with(Mockery::type(Server::class));

    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor), app(AuditLogger::class));

    try {
        $runner->run($restore);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('snapshot');
    }

    expect($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
});

it('restic restore non-zero exit: marks FAILED with error tail', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [
        'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
        'restore_logs' => "Fatal: unable to open repo at s3:...\npermission denied\n",
    ]);

    try {
        $runner->run($restore);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Fatal');
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toContain('permission denied')
        ->and($restore->completed_at)->not->toBeNull();
});

it('restore timeout: kills container and marks FAILED', function (): void {
    // Polling reads backup.* config (shared ResticWrapper poll loop)
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 1]);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [
        // Always running → poll loops until max_run_seconds
        'restore_state_running' => '{"Running":true,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":true,"ExitCode":0}',
    ], function ($command): ?CommandResult {
        if (str_contains($command, 'docker kill')) {
            return new CommandResult(0, '');
        }

        return null;
    });

    try {
        $runner->run($restore);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('timed out');
    }

    $restore->refresh();
    $target = $runner->buildTargetPath($restore);

    expect($restore->status)->toBe(RestoreStatus::FAILED)
        // A restore killed mid-flight leaves a partial tree behind: the finally
        // removes it too, not just the container.
        ->and(collect($executed)->filter(fn ($c) => str_starts_with($c, 'rm -rf '))->values()->all())
        ->toBe(["rm -rf '{$target}' 2>/dev/null || true"]);
});

describe('Cross-host restore (target_server_id set)', function (): void {
    beforeEach(function (): void {
        config(['restore.base_dir' => '/var/tmp/stratum/restores']);
    });

    it('restores on target server: snapshots probe and restore run on target', function (): void {
        $sourceServer = Server::factory()->create();
        $targetServer = Server::factory()->create();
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
            'server_id' => $sourceServer->id,
            'destination_id' => $destination->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'abc123',
            'manifest' => ['db_dumps' => [['status' => 'ok']]],
        ]);
        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => true,
            'restore_persistent' => true,
            'target_path' => null,
        ]);

        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps"];
        $sourceExecuted = [];
        $targetExecuted = [];
        [$runner, $dispatcher] = makeCrossHostRestoreRunner($sourceServer, $targetServer, $sourceExecuted, $targetExecuted, $snapshotPaths);
        $runner->run($restore);

        $expectedTarget = "/var/tmp/stratum/restores/{$targetServer->id}/{$backup->id}/{$restore->id}";

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED)
            ->and($restore->target_path)->toBe($expectedTarget)
            ->and($restore->error)->toBeNull()
            ->and($restore->completed_at)->not->toBeNull();

        // Snapshots probe ran on TARGET server
        expect(collect($targetExecuted)->filter(fn ($c) => str_contains($c, 'snapshots abc123 --json'))->count())->toBe(1);
        expect(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, 'snapshots abc123 --json'))->count())->toBe(0);

        // Restore launched on TARGET server
        $restoreCmds = collect($targetExecuted)->filter(fn ($c) => str_contains($c, 'restore abc123'))->values();
        expect($restoreCmds)->toHaveCount(1);
        $cmd = $restoreCmds->first();
        expect($cmd)->toContain('restore abc123')
            ->and($cmd)->toContain('--target')
            ->and($cmd)->toContain('--target '.var_export($expectedTarget, true))
            ->and($cmd)->toContain("-v '{$expectedTarget}':'{$expectedTarget}'");

        // No restore commands on source server
        expect(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, 'restore abc123'))->count())->toBe(0);
    });

    it('db-only cross-host restore uses dump dir from SOURCE server id', function (): void {
        $sourceServer = Server::factory()->create();
        $targetServer = Server::factory()->create();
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
            'server_id' => $sourceServer->id,
            'destination_id' => $destination->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'abc123',
            'manifest' => ['db_dumps' => [['status' => 'ok']]],
        ]);
        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => true,
            'restore_persistent' => false,
            'target_path' => null,
        ]);

        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps"];
        $sourceExecuted = [];
        $targetExecuted = [];
        [$runner, $dispatcher] = makeCrossHostRestoreRunner($sourceServer, $targetServer, $sourceExecuted, $targetExecuted, $snapshotPaths);
        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        // Restore command on target server should include the dump dir from SOURCE server
        $restoreCmd = collect($targetExecuted)->filter(fn ($c) => str_contains($c, 'restore abc123'))->values()->first();
        $expectedDumpDir = "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps";
        expect($restoreCmd)->toContain("--include '{$expectedDumpDir}'")
            ->and($restoreCmd)->not->toContain('/srv/jellyfin');
    });

    it('cross-host mid-restore restic failure flips row to FAILED with error tail and target-teardown', function (): void {
        $sourceServer = Server::factory()->create();
        $targetServer = Server::factory()->create();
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
            'server_id' => $sourceServer->id,
            'destination_id' => $destination->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'abc123',
            'manifest' => ['db_dumps' => [['status' => 'ok']]],
        ]);
        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => true,
            'restore_persistent' => true,
            'target_path' => null,
        ]);

        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps"];
        $sourceExecuted = [];
        $targetExecuted = [];
        [$runner, $dispatcher] = makeCrossHostRestoreRunner($sourceServer, $targetServer, $sourceExecuted, $targetExecuted, $snapshotPaths, [
            'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
            'restore_logs' => "Fatal: unable to open repo at s3:...\npermission denied\n",
        ]);

        try {
            $runner->run($restore);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('Fatal');
        }

        $restore->refresh();
        $expectedTarget = "/var/tmp/stratum/restores/{$targetServer->id}/{$backup->id}/{$restore->id}";

        // 1. Restore row flips to FAILED
        expect($restore->status)->toBe(RestoreStatus::FAILED)
            ->and($restore->error)->toContain('permission denied')
            ->and($restore->completed_at)->not->toBeNull();

        // 2. Error tail is captured (already asserted above via $restore->error)

        // 3. Partial-target-tree `rm -rf` teardown executes on TARGET host and never on SOURCE host
        $teardownCommands = collect($targetExecuted)->filter(fn ($c) => str_starts_with($c, 'rm -rf '))->values()->all();
        expect($teardownCommands)->toBe(["rm -rf '{$expectedTarget}' 2>/dev/null || true"]);
        expect(collect($sourceExecuted)->filter(fn ($c) => str_starts_with($c, 'rm -rf '))->count())->toBe(0);
    });

    it('deleted target server: throws and flips row to FAILED', function (): void {
        $sourceServer = Server::factory()->create();
        $targetServer = Server::factory()->create();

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
            'server_id' => $sourceServer->id,
            'destination_id' => $destination->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'abc123',
            'manifest' => ['db_dumps' => [['status' => 'ok']]],
        ]);
        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => true,
            'restore_persistent' => true,
            'target_path' => null,
        ]);

        // Now delete the target server - this should set target_server_id to NULL on the restore
        // But we need to test the case where target_server_id is set but the relation resolves to null
        // Actually, with nullOnDelete(), the restore's target_server_id becomes NULL when server is deleted
        // So we need to manually set it back to test the deleted-target guard
        $targetServer->delete();
        $restore->update(['target_server_id' => $targetServer->id]); // Manually set to deleted server's ID

        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($sourceServer, $executed, $snapshotPaths);

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toBe('target server no longer exists');
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED)
            ->and($restore->error)->toContain('target server no longer exists')
            ->and($restore->completed_at)->not->toBeNull();

        // No executor commands should have been dispatched
        expect($executed)->toBeEmpty();
    });

    /*
    |--------------------------------------------------------------------------
    | Job-outcome audit entries (16l)
    |--------------------------------------------------------------------------
    |
    | Drives the real RestoreRunner with the canned executor, then reads the
    | audit row the run produced. The row is written by the same code path
    | production runs — nothing here calls AuditLogger directly.
    |
    */

    it('a COMPLETED restore writes one SUCCESS audit row, attributed to the server owner', function (): void {
        config(['restore.base_dir' => '/var/tmp/test-restores']);
        [$server, $destination, $backup, $restore] = createRestorableFixtures();

        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $runner->run($restore);

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();

        expect($log->result)->toBe(AuditResult::SUCCESS)
            ->and($log->user_id)->toBe($server->user_id)
            ->and($log->resource_type)->toBe(Restore::class)
            ->and($log->resource_id)->toBe($restore->id)
            ->and($log->resource_label)->toBe("Restore #{$restore->id} for {$server->name}")
            ->and($log->context['restore_id'])->toBe($restore->id)
            ->and($log->context['server_id'])->toBe($server->id)
            ->and($log->context['backup_id'])->toBe($backup->id)
            ->and($log->context)->not->toHaveKey('error');
    });

    it('a FAILED restore writes one FAILURE audit row carrying the same redacted error tail as the row', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();

        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [
            'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
            'restore_logs' => "Fatal: unable to open repo at s3:...\npermission denied\n",
        ]);

        try {
            $runner->run($restore);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // expected
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED);

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();

        expect($log->result)->toBe(AuditResult::FAILURE)
            ->and($log->user_id)->toBe($server->user_id)
            ->and($log->resource_type)->toBe(Restore::class)
            ->and($log->resource_id)->toBe($restore->id)
            ->and($log->resource_label)->toBe("Restore #{$restore->id} for {$server->name}")
            ->and($log->context['restore_id'])->toBe($restore->id)
            ->and($log->context['server_id'])->toBe($server->id)
            ->and($log->context['backup_id'])->toBe($backup->id)
            // The audit row carries the same scrubbed tail the FAILED row stores.
            ->and($log->context['error'])->toBe($restore->error)
            ->and($log->context['error'])->toContain('permission denied');
    });

    it('a restore refused before any command is still audited as a FAILURE outcome', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $backup->update(['status' => BackupStatus::FAILED]);

        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, []);

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            // expected
        }

        expect($restore->fresh()->status)->toBe(RestoreStatus::FAILED);

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();
        expect($log->result)->toBe(AuditResult::FAILURE)
            ->and($log->context['error'])->toContain('not restorable');
    });
});
