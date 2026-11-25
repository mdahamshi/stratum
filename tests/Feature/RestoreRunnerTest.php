<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Feature tests for RestoreRunner.
 *
 * Follows the exact-command-dispatch stub pattern from BackupRunnerTest.
 * Asserts the full expected command sequence for a restore:
 * snapshots probe → restore launch → poll inspect → logs → cleanup,
 * plus the Restore row lifecycle (COMPLETED / FAILED, never in-place).
 */

/**
 * Create the standard fixtures: server, destination, COMPLETED backup with a
 * snapshot, and a QUEUED restore row.
 */
function makeRestoreRunner(Server $server, array &$executed, array $snapshotPaths, array $overrides = [], ?Closure $before = null): array
{
    [$executor] = cannedRestoreExecutor($server, $snapshotPaths, $executed, $overrides, $before);
    $fakeRootTree = new RootTree($executor);
    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor, $fakeRootTree), app(AuditLogger::class));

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

            // RootTree prepare (uid/gid probes + root-container boundary)
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            // df -Pk free-space probe (generous by default)
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // rm -rf of a restored tree (retention teardown)
            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, "snapshots --summary 'abc123' --json")) {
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
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore --json abc123')) {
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

/**
 * Build a `restic ls --json <snapshot> <dir>` line stream naming $dir's direct
 * children, matching the pinned restic 0.19.1 shape (snapshot header + the
 * requested dir node + one node per named child).
 *
 * @param  list<string>  $names
 */
function restoreLsFixture(string $dir, array $names): string
{
    $dir = rtrim($dir, '/');
    $lines = [
        json_encode(['id' => 'abc123', 'message_type' => 'snapshot', 'struct_type' => 'snapshot']),
        json_encode(['name' => basename($dir), 'type' => 'dir', 'path' => $dir, 'message_type' => 'node', 'struct_type' => 'node']),
    ];

    foreach ($names as $name) {
        $lines[] = json_encode(['name' => $name, 'type' => 'file', 'path' => "{$dir}/{$name}", 'message_type' => 'node', 'struct_type' => 'node']);
    }

    return implode("\n", $lines);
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
    $fakeRootTree = new RootTree($dispatcher);
    $runner = new RestoreRunner($dispatcher, new ResticRepository, new ResticWrapper($dispatcher), new RestoreTreeRetention($dispatcher, $fakeRootTree), app(AuditLogger::class));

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
    expect(collect($executed)->filter(fn ($c) => str_contains($c, "snapshots --summary 'abc123' --json"))->count())->toBe(1);

    // Restore launched with --target + host bind mount; never in-place
    $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values();
    expect($restoreCmds)->toHaveCount(1);
    $cmd = $restoreCmds->first();
    expect($cmd)->toContain('restore --json abc123')
        ->and($cmd)->toContain('--target')
        ->and($cmd)->toContain('--target '.var_export($expectedTarget, true))
        ->and($cmd)->toContain("-v '{$expectedTarget}':'{$expectedTarget}'");

    // RootTree::prepare() ran before the restore: uid/gid probes + boundary chown
    // (once for base_dir, once for the restore target)
    $prepareUids = collect($executed)->filter(fn ($c) => $c === 'id -u')->values();
    $prepareGids = collect($executed)->filter(fn ($c) => $c === 'id -g')->values();
    $prepareCmds = collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint sh') && str_contains($c, 'chown'))->values();
    expect($prepareUids)->toHaveCount(2)
        ->and($prepareGids)->toHaveCount(2)
        ->and($prepareCmds)->toHaveCount(2);
    $targetPrepareCmds = collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, $expectedTarget))->values();
    expect($targetPrepareCmds)->toHaveCount(1);
    $prepareCmd = $targetPrepareCmds->first();
    expect($prepareCmd)->toContain('chown 1000:1000')
        ->and($prepareCmd)->toContain($expectedTarget);
    // Ordering: prepare (uid/gid + boundary) happens before the restore launch
    $prepareIndex = array_search($prepareCmd, $executed, true);
    $restoreIndex = array_search($cmd, $executed, true);
    $uidIndex = array_search('id -u', $executed, true);
    $gidIndex = array_search('id -g', $executed, true);
    expect($uidIndex)->toBeLessThan($prepareIndex)
        ->and($gidIndex)->toBeLessThan($prepareIndex)
        ->and($prepareIndex)->toBeLessThan($restoreIndex);

    // Logs (1x) + cleanup rm (2x: pre-cleanup + post cleanup) ran
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker logs') && str_contains($c, 'stratum-restic-restore-'))->count())->toBe(2);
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

    $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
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

    $restoreCmd2 = collect($executed2)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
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
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all())
        ->toBe(["docker run --rm -v '".dirname($target)."':'".dirname($target)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$target}'"]);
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
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm')))->toHaveCount(0);
});

it('non-completed backup: refuses to restore and marks FAILED', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with(Mockery::type(Server::class));

    $fakeRootTree = new RootTree($executor);
    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor, $fakeRootTree), app(AuditLogger::class));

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

    $fakeRootTree = new RootTree($executor);
    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor, $fakeRootTree), app(AuditLogger::class));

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
    config(['backup.poll_interval_ms' => 10]);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [
        // Always running → poll loops until max_run_seconds
        'restore_state_running' => '{"Running":true,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":true,"ExitCode":0}',
    ], function ($command): ?CommandResult {
        if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
            config(['backup.max_run_seconds' => 1]);
        }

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
        ->and(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all())
        ->toBe(["docker run --rm -v '".dirname($target)."':'".dirname($target)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$target}'"]);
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
            'path_prefix' => 'test/repo',
        ]);
        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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
        expect(collect($targetExecuted)->filter(fn ($c) => str_contains($c, "snapshots --summary 'abc123' --json"))->count())->toBe(1);
        expect(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, "snapshots --summary 'abc123' --json"))->count())->toBe(0);

        // Restore launched on TARGET server
        $restoreCmds = collect($targetExecuted)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values();
        expect($restoreCmds)->toHaveCount(1);
        $cmd = $restoreCmds->first();
        expect($cmd)->toContain('restore --json abc123')
            ->and($cmd)->toContain('--target')
            ->and($cmd)->toContain('--target '.var_export($expectedTarget, true))
            ->and($cmd)->toContain("-v '{$expectedTarget}':'{$expectedTarget}'");

        // No restore commands on source server
        expect(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);

        // RootTree::prepare() runs on the EXECUTION (target) host, not the source host
        // (once for base_dir, once for the restore target)
        expect(collect($targetExecuted)->filter(fn ($c) => $c === 'id -u')->count())->toBe(2)
            ->and(collect($targetExecuted)->filter(fn ($c) => $c === 'id -g')->count())->toBe(2);
        $targetPrepareCmds = collect($targetExecuted)->filter(fn ($c) => str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, $expectedTarget))->values();
        expect($targetPrepareCmds)->toHaveCount(1);
        $targetPrepareCmd = $targetPrepareCmds->first();
        expect($targetPrepareCmd)->toContain('chown 1000:1000')
            ->and($targetPrepareCmd)->toContain($expectedTarget);
        // Ordering on target: prepare before restore
        $prepareIndex = array_search($targetPrepareCmd, $targetExecuted, true);
        $restoreIndex = array_search($cmd, $targetExecuted, true);
        expect($prepareIndex)->toBeLessThan($restoreIndex);
        // Source host never sees the prepare probes
        expect(collect($sourceExecuted)->filter(fn ($c) => $c === 'id -u')->count())->toBe(0)
            ->and(collect($sourceExecuted)->filter(fn ($c) => $c === 'id -g')->count())->toBe(0)
            ->and(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, '--entrypoint sh') && str_contains($c, 'chown'))->count())->toBe(0);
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
            'path_prefix' => 'test/repo',
        ]);
        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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
        $restoreCmd = collect($targetExecuted)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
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
            'path_prefix' => 'test/repo',
        ]);
        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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
        $teardownCommands = collect($targetExecuted)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all();
        expect($teardownCommands)->toBe(["docker run --rm -v '".dirname($expectedTarget)."':'".dirname($expectedTarget)."' --entrypoint rm 'restic/restic:0.19.1' -rf '{$expectedTarget}'"]);
        expect(collect($sourceExecuted)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->count())->toBe(0);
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
            'path_prefix' => 'test/repo',
        ]);
        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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

        // Deleting the target server nulls target_server_id on the restore via the FK's
        // nullOnDelete() rule, and a model update() cannot undo that: the in-memory value
        // already holds the stale id, so Eloquent's dirty check issues no UPDATE. The FK
        // likewise makes a live dangling row impossible, so suspend FK enforcement after the
        // delete and write the stale id straight to the DB. After the refresh the guard faces
        // a REAL dangling row, as a defensive runner reload would see — not merely a stale
        // in-memory model.
        $targetServer->delete();

        DB::statement('SET session_replication_role = replica');

        try {
            DB::table('restores')->where('id', $restore->id)->update(['target_server_id' => $targetServer->id]);
            $restore->refresh();

            expect(DB::table('restores')->where('id', $restore->id)->value('target_server_id'))->toBe($targetServer->id)
                ->and($restore->target_server_id)->toBe($targetServer->id)
                ->and($restore->targetServer)->toBeNull();

            $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$sourceServer->id}/{$backup->id}/dumps"];
            $executed = [];
            [$runner, $executor] = makeRestoreRunner($sourceServer, $executed, $snapshotPaths);

            try {
                $runner->run($restore);
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                expect($e->getMessage())->toBe('target server no longer exists');
            }
        } finally {
            DB::statement('SET session_replication_role = DEFAULT');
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

/*
|--------------------------------------------------------------------------
| Explicit include_paths mode (Phase 8, task 19d)
|--------------------------------------------------------------------------
|
| When Restore.include_paths is non-null, it REPLACES component-preset
| derivation. Semantics:
| - include_paths === [] → InvalidArgumentException
| - include_paths === null → component-preset behavior (byte-identical)
| - Paths validated against snapshot: absolute, no '..', must exist in snapshot
| - Glob metacharacters (*, ?, [, ]) backslash-escaped before shell-quoting
| - Deduplication applied
| - include_paths_count added to audit context on SUCCESS and FAILURE
| - Target path unchanged (buildTargetPath() always)
*/

describe('Explicit include_paths mode', function (): void {
    beforeEach(function (): void {
        config([
            'restore.base_dir' => '/var/tmp/test-restores',
            // Keep the restic ls parent-probe poll loop fast in tests.
            'restore.browse_timeout_seconds' => 30,
            'restore.browse_poll_interval_ms' => 1,
            'restore.browse_max_entries' => 1000,
            'restore.browse_max_output_bytes' => 2097152,
        ]);
    });

    it('null include_paths uses component-preset behavior (regression)', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = null;
        $restore->restore_databases = false;
        $restore->restore_persistent = true;

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/srv/jellyfin'")
            ->and($restoreCmd)->not->toContain('/dumps');
    });

    it('empty include_paths array throws InvalidArgumentException', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = [];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('include_paths must not be an empty array');
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED);
        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('relative path rejected', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['relative/path'];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('do not exist in the snapshot');
        }

        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('path with .. segments rejected', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/../etc/passwd'];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('do not exist in the snapshot');
        }

        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('path not in snapshot rejected', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/nonexistent/path'];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('do not exist in the snapshot');
        }

        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('single file restore from snapshot (validated via its parent listing)', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        // The snapshot root is the folder; the selected file is a direct child,
        // so its existence is proven by listing the parent directory.
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths, [
            'ls_logs' => restoreLsFixture('/srv/jellyfin', ['config.yaml', 'data.db']),
        ]);
        $restore->include_paths = ['/srv/jellyfin/config.yaml'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        // The parent directory was listed to prove the file exists.
        $lsCmd = collect($executed)->first(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, ' ls '));
        expect($lsCmd)->toBeString()->toContain("ls 'abc123' '/srv/jellyfin' --json");

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/srv/jellyfin/config.yaml'")
            ->and($restoreCmd)->not->toContain('/srv/jellyfin/data.db');
    });

    it('rejects a path whose parent listing succeeds but does not name it', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths, [
            // The parent is readable but the requested basename is absent.
            'ls_logs' => restoreLsFixture('/srv/jellyfin', ['config.yaml', 'data.db']),
        ]);
        $restore->include_paths = ['/srv/jellyfin/secrets.env'];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('do not exist in the snapshot');
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED)
            ->and(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('fails loudly when the existence proof cannot run (repo lock/busy) — never best-effort', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths, [
            'ls_state_stopped' => '{"Running":false,"ExitCode":11}',
            'ls_logs' => '{"message_type":"exit_error","code":11,"message":"unable to create lock in backend: repository is already locked exclusively by PID 1"}',
        ]);
        $restore->include_paths = ['/srv/jellyfin/config.yaml'];

        try {
            $runner->run($restore);
            $this->fail('Expected ResticRepositoryBusyException');
        } catch (ResticRepositoryBusyException) {
            // expected — a busy repo must fail the row, never validate the path
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED);

        // The path was never accepted and no restore container launched.
        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it("rejects '../' traversal and relative paths in one pass, and never launches a restore", function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/../etc/passwd', 'relative/path', '/srv/jellyfin'];

        try {
            $runner->run($restore);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())
                ->toContain('/srv/../etc/passwd')
                ->toContain('relative/path');
        }

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::FAILED);
        expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(0);
    });

    it('single folder restore from snapshot', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/jellyfin'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/srv/jellyfin'")
            ->and($restoreCmd)->not->toContain('/srv/nzbget');
    });

    it('multi-select across directories', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', '/srv/radarr', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/jellyfin', '/srv/radarr'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/srv/jellyfin'")
            ->and($restoreCmd)->toContain("--include '/srv/radarr'")
            ->and($restoreCmd)->not->toContain('/srv/nzbget');
    });

    it('deduplicates include_paths', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/jellyfin', '/srv/jellyfin', '/srv/nzbget'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        $jellyfinCount = substr_count($restoreCmd, '/srv/jellyfin');
        expect($jellyfinCount)->toBe(1);
    });

    it('star glob metacharacter backslash-escaped (tripwire: sibling glob match NOT restored)', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/data/test*glob', '/data/test?glob', '/data/test[bracket]glob', '/data/normal', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/data/test*glob'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        // The path should be backslash-escaped for literal matching
        expect($restoreCmd)->toContain("--include '/data/test\\*glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test?glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test[bracket]glob'");
    });

    it('question glob metacharacter backslash-escaped', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/data/test*glob', '/data/test?glob', '/data/test[bracket]glob', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/data/test?glob'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/data/test\\?glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test*glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test[bracket]glob'");
    });

    it('bracket glob metacharacter backslash-escaped', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/data/test*glob', '/data/test?glob', '/data/test[bracket]glob', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/data/test[bracket]glob'];

        $runner->run($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--include '/data/test\\[bracket\\]glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test*glob'")
            ->and($restoreCmd)->not->toContain("--include '/data/test?glob'");
    });

    it('target path is always buildTargetPath() — include_paths never changes target', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/jellyfin'];
        $restore->target_path = '/custom/target/should/be/ignored';

        $runner->run($restore);

        $restore->refresh();
        $expectedTarget = "/var/tmp/test-restores/{$server->id}/{$backup->id}/{$restore->id}";
        expect($restore->target_path)->toBe($expectedTarget);

        $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
        expect($restoreCmd)->toContain("--target '{$expectedTarget}'")
            ->and($restoreCmd)->not->toContain('/custom/target/should/be/ignored');
    });

    it('audit context carries include_paths_count on SUCCESS', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/srv/jellyfin', '/srv/nzbget'];

        $runner->run($restore);

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();
        expect($log->result)->toBe(AuditResult::SUCCESS)
            ->and($log->context['include_paths_count'])->toBe(2);
    });

    it('audit context carries include_paths_count on FAILURE', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = ['/nonexistent/path'];

        try {
            $runner->run($restore);
        } catch (InvalidArgumentException) {
            // expected
        }

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();
        expect($log->result)->toBe(AuditResult::FAILURE)
            ->and($log->context['include_paths_count'])->toBe(0);
    });

    it('audit context carries include_paths_count on validation FAILURE (empty array)', function (): void {
        [$server, $destination, $backup, $restore] = createRestorableFixtures();
        $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
        $executed = [];
        [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
        $restore->include_paths = [];

        try {
            $runner->run($restore);
        } catch (InvalidArgumentException) {
            // expected
        }

        $log = AuditLog::where('action', AuditAction::RESTORE_RUN)->sole();
        expect($log->result)->toBe(AuditResult::FAILURE)
            ->and($log->context['include_paths_count'])->toBe(0);
    });
});

it('persists restic progress on the restore row from a restore --json status stream', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores', 'backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths, [
        'restore_logs' => <<<'JSON'
{"message_type":"status","percent_done":0.42,"total_files":10,"total_bytes":1024,"files_done":5,"bytes_restored":512}
JSON,
    ]);

    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED)
        ->and($restore->progress_percent)->toBe(42.0)
        ->and($restore->progress_bytes_done)->toBe(512)
        ->and($restore->progress_total_bytes)->toBe(1024)
        ->and($restore->progress_files_done)->toBe(5)
        ->and($restore->progress_total_files)->toBe(10);
});

it('launched restore command contains --json and still contains --target and --include flags', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->restore_databases = false;
    $restore->restore_persistent = true;

    $snapshotPaths = ['/srv/jellyfin', '/srv/nzbget', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);

    $runner->run($restore);

    $restoreCmd = collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->values()->first();
    expect($restoreCmd)->toContain('restore --json abc123')
        ->and($restoreCmd)->toContain('--target')
        ->and($restoreCmd)->toContain("--include '/srv/jellyfin'")
        ->and($restoreCmd)->toContain("--include '/srv/nzbget'");
});

it('restores from the backup\'s repository path after the destination path changes', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => 'https://a.example.com',
        'bucket' => 'location-a-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'path-b',
    ]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'path-a',
        'repository_password' => 'pass-a',
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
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

    // Change the account's endpoint and bucket to location B
    $destination->update([
        'endpoint' => 'https://b.example.com',
        'bucket' => 'location-b-bucket',
    ]);

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);

    $allCommands = implode("\n", $executed);
    expect($allCommands)->toContain('path-a')
        ->and($allCommands)->toContain('pass-a')
        ->and($allCommands)->not->toContain('path-b')
        ->and($allCommands)->not->toContain('pass-b')
        // Assert the restore env keeps the pinned URL (location A)
        ->and($allCommands)->toContain('https://a.example.com')
        ->and($allCommands)->toContain('location-a-bucket')
        ->and($allCommands)->not->toContain('https://b.example.com')
        ->and($allCommands)->not->toContain('location-b-bucket');
});

test('pre-purge backup: throws InvalidArgumentException naming the purge before snapshot checks', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    // Set up a purged repository with purge date before backup completion
    $repository = $backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    $backup->completed_at = Carbon::now()->subDays(2);
    $backup->save();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);

    try {
        $runner->run($restore);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('purged');
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toContain('purged');

    // No executor commands should have been dispatched (refused before snapshot checks)
    expect($executed)->toBeEmpty();
});

test('post-purge backup: allowed to restore normally', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    // Set up a purged repository with purge date before backup completion
    $repository = $backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    // But this backup was completed AFTER the purge
    $backup->completed_at = Carbon::now()->subHour();
    $backup->save();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, $snapshotPaths);
    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);

    // Restore should have executed normally
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restore --json abc123'))->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Pre-flight disk-space gate
|--------------------------------------------------------------------------
*/

it('refuses a restore that cannot fit on disk (pre-flight gate)', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 4 * 1024 ** 3]]]);

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin'], [], function ($command): ?CommandResult {
        if (str_contains($command, 'df -Pk')) {
            return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 1048576      22% /\n");
        }

        return null;
    });

    try {
        $runner->run($restore);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Insufficient disk space');
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toContain('4294967296')
        ->and($restore->error)->toContain('6442450944')
        ->and($restore->error)->toContain('1073741824')
        ->and($restore->target_path)->not->toBeNull();

    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore --json abc123')))->toHaveCount(0);
});

it('proceeds when df output is unreadable (fail-open)', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 4 * 1024 ** 3]]]);

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin'], [], function ($command): ?CommandResult {
        if (str_contains($command, 'df -Pk')) {
            return new CommandResult(0, "garbage output with no columns\n");
        }

        return null;
    });

    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore --json abc123')))->toHaveCount(1);
});

it('proceeds when there is sufficient free space', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 4 * 1024 ** 3]]]);

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin']);

    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
});

it('runs the disk-space gate after target resolution but before restore invocation', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 4 * 1024 ** 3]]]);

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin']);

    $runner->run($restore);

    $dfIndex = null;
    $restoreIndex = null;
    foreach ($executed as $i => $cmd) {
        if ($dfIndex === null && str_contains($cmd, 'df -Pk')) {
            $dfIndex = $i;
        }
        if ($restoreIndex === null && str_contains($cmd, 'restic/restic') && str_contains($cmd, 'restore --json abc123')) {
            $restoreIndex = $i;
        }
    }

    expect($dfIndex)->not->toBeNull()
        ->and($restoreIndex)->not->toBeNull()
        ->and($dfIndex)->toBeLessThan($restoreIndex);
});

it('pre-creates base_dir through RootTree before the df probe', function (): void {
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => ['snapshot' => ['total_bytes' => 4 * 1024 ** 3]]]);

    $base = rtrim((string) config('restore.base_dir', '/var/tmp/stratum/restores'), '/');

    $executed = [];
    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin']);

    $runner->run($restore);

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

it('completes with compose_warnings populated when compose carries an unmatched absolute env_file', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => [
        'db_dumps' => [['status' => 'ok']],
        'compose_files' => [
            [
                'project' => 'app',
                'working_dir' => '/opt/app',
                'files' => ['/opt/app/docker-compose.yml'],
            ],
        ],
    ]]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/unmatched.env\n";

    $executed = [];
    $dumpPoll = 0;
    $before = function (string $command) use ($composeYaml, &$dumpPoll): ?CommandResult {
        if (! str_contains($command, 'stratum-restic-dump-')) {
            return null;
        }
        if (str_starts_with($command, 'docker rm -f')) {
            return new CommandResult(0, '');
        }
        if (str_contains($command, 'docker run -d')) {
            return new CommandResult(0, 'dump-container-id');
        }
        if (str_contains($command, 'docker inspect --format')) {
            $dumpPoll++;

            return new CommandResult(0, $dumpPoll === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
        }
        if (str_contains($command, 'docker logs')) {
            return new CommandResult(0, $composeYaml);
        }

        return new CommandResult(0, '');
    };

    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [], $before);
    app()->instance(ServerExecutor::class, $executor);
    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
    expect($restore->compose_warnings)->toBe([
        ['project' => 'app', 'warnings' => ['env_file /opt/app/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file']],
    ]);
});

it('completes with compose_warnings null when compose carries no warnings', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => [
        'db_dumps' => [['status' => 'ok']],
        'compose_files' => [
            [
                'project' => 'app',
                'working_dir' => '/opt/app',
                'files' => ['/opt/app/docker-compose.yml'],
            ],
        ],
    ]]);

    $composeYaml = "services:\n  web:\n    image: nginx\n";

    $executed = [];
    $dumpPoll = 0;
    $before = function (string $command) use ($composeYaml, &$dumpPoll): ?CommandResult {
        if (! str_contains($command, 'stratum-restic-dump-')) {
            return null;
        }
        if (str_starts_with($command, 'docker rm -f')) {
            return new CommandResult(0, '');
        }
        if (str_contains($command, 'docker run -d')) {
            return new CommandResult(0, 'dump-container-id');
        }
        if (str_contains($command, 'docker inspect --format')) {
            $dumpPoll++;

            return new CommandResult(0, $dumpPoll === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
        }
        if (str_contains($command, 'docker logs')) {
            return new CommandResult(0, $composeYaml);
        }

        return new CommandResult(0, '');
    };

    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [], $before);
    app()->instance(ServerExecutor::class, $executor);
    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
    expect($restore->compose_warnings)->toBeNull();
});

it('stays COMPLETED when compose warning persistence fails', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $backup->update(['manifest' => [
        'db_dumps' => [['status' => 'ok']],
        'compose_files' => [
            [
                'project' => 'app',
                'working_dir' => '/opt/app',
                'files' => ['/opt/app/docker-compose.yml'],
            ],
        ],
    ]]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/unmatched.env\n";

    $executed = [];
    $dumpPoll = 0;
    $before = function (string $command) use (&$dumpPoll): ?CommandResult {
        if (! str_contains($command, 'stratum-restic-dump-')) {
            return null;
        }
        if (str_starts_with($command, 'docker rm -f')) {
            return new CommandResult(0, '');
        }
        if (str_contains($command, 'docker run -d')) {
            return new CommandResult(1, '', 'dump launch failed');
        }
        if (str_contains($command, 'docker inspect --format')) {
            return new CommandResult(0, '{"Running":false,"ExitCode":1}');
        }
        if (str_contains($command, 'docker logs')) {
            return new CommandResult(0, '');
        }

        return new CommandResult(0, '');
    };

    [$runner, $executor] = makeRestoreRunner($server, $executed, ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"], [], $before);
    app()->instance(ServerExecutor::class, $executor);
    $runner->run($restore);

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
    expect($restore->compose_warnings)->toBeNull();

    expect(AuditLog::where('action', AuditAction::RESTORE_RUN)->where('result', AuditResult::FAILURE)->count())->toBe(0);
    expect(Alert::where('alert_type', AlertType::RESTORE_FAILED)->count())->toBe(0);
});
