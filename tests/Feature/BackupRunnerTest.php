<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Exceptions\TimeoutException;
use App\Jobs\RunBackupPlanJob;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Notifications\BackupCompletedWithSkipsNotification;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Backup\StaleInFlightBackupReaper;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\PlanFinalization;
use App\Services\Shared\RootTree;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\E2E\WireFixtures;

/**
 * Feature tests for BackupRunner.
 *
 * Mocks ServerExecutor following the exact-command-dispatch stub pattern
 * from StorageDiscoveryServiceTest. Asserts full expected command sequence + order:
 * guard → row adopted (or created) → dumps launched → init probe → restic launch
 * → poll inspect → logs → cleanup.
 */

/**
 * Build a canned ServerExecutor for compose staging backup operations.
 *
 * This helper consolidates the common compose-staging mock logic used by
 * the two runner-level compose tests. It handles:
 * - docker ps / inspect
 * - dump container launch, polling, logs, cleanup
 * - restic probe, init, backup launch, polling, logs, snapshots, cleanup
 * - integrity check containers
 * - compose staging dir mkdir/cleanup
 * - dumps staging dir mkdir/cleanup
 * - compose file operations (test -f, cat, base64 write)
 *
 * Override any config key to customize behavior for specific test scenarios.
 */
function cannedComposeBackupExecutor(
    Server $server,
    array &$executed,
    array $overrides = []
): ServerExecutor {
    $defaults = [
        // docker ps -q
        'docker_ps' => '',
        // docker inspect --format '{{json .}}'
        'docker_inspect' => '',
        // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
        'image_inspect' => '',
        // docker rm -f (generic cleanup)
        'docker_rm' => new CommandResult(0, ''),
        // restic cat config (probe)
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        // restic init
        'restic_init' => new CommandResult(0, ''),
        // restic backup launch
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        // restic stats launch (for snapshotFootprint)
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        // restic snapshots launch
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        // docker logs for restic backup
        'docker_restic_logs' => <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        // docker logs for snapshots
        'docker_snapshots_logs' => '[]',
        // docker logs for stats container
        'docker_restic_stats_logs' => '{}',
        // docker logs for dump containers
        'docker_dump_logs' => '',
        // docker logs for integrity containers
        'docker_integrity_logs' => '',
        // Compose file operations
        'compose_test_f_ok' => new CommandResult(0, "OK\n"),
        'compose_cat_ok' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'compose_cat_fail' => new CommandResult(1, 'No such file or directory'),
        'compose_base64_write_ok' => new CommandResult(0, ''),
        // docker inspect state responses
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
    ];

    $config = array_merge($defaults, $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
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

            // docker ps -q
            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }

            // docker inspect --format '{{json .}}' for container detection
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }

            // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
            if (str_starts_with($command, "docker image inspect --format '{{.Id}} {{json .RepoDigests}}'")) {
                return new CommandResult(0, $config['image_inspect']);
            }

            // docker run -d for dump containers
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }

            // docker inspect state for dump container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;
                if ($dumpPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for dump container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, $config['docker_dump_logs']);
            }

            // test -f for dump file verification
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }

            // docker rm -f for dump containers
            if (str_starts_with($command, 'docker rm -f stratum-dump-')) {
                return $config['docker_rm'];
            }

            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }

            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }

            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }

            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }

            // docker inspect state for restic container (polling) - main backup container
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-init-') && ! str_contains($command, 'stratum-restic-snap-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for restic backup container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-snap-') && ! str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, $config['docker_restic_logs']);
            }

            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker rm -f snapshots container
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['docker_rm'];
            }

            // docker inspect state for stats container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for stats container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, $config['docker_restic_stats_logs']);
            }

            // docker rm -f stats container
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return $config['docker_rm'];
            }

            // docker rm -f restic container (backup container, not snapshots)
            if (str_contains($command, 'docker rm -f stratum-restic-') && ! str_contains($command, 'stratum-restic-snap-') && ! str_contains($command, 'stratum-restic-init-')) {
                return $config['docker_rm'];
            }

            // staging dir cleanup (dumps)
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // compose: test -f for compose files and .env (source check)
            if (str_starts_with($command, 'test -f ') && (str_contains($command, '/home/user/myproject/') || str_contains($command, '.env')) && ! str_contains($command, '/compose/')) {
                return $config['compose_test_f_ok'];
            }

            // compose: test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return $config['compose_test_f_ok'];
            }

            // compose: cat for compose files and .env (source read)
            if (str_starts_with($command, 'cat ') && (str_contains($command, '/home/user/myproject/') || str_contains($command, '.env'))) {
                if (isset($config['compose_cat_handler']) && is_callable($config['compose_cat_handler'])) {
                    return $config['compose_cat_handler']($command, $config);
                }

                return $config['compose_cat_ok'];
            }

            // compose: base64 write to staging destination
            if (str_contains($command, 'base64 -d >') && str_contains($command, '/compose/')) {
                return $config['compose_base64_write_ok'];
            }

            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return $config['docker_rm'];
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll = 0;
                $integrityPoll++;
                if ($integrityPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, $config['docker_integrity_logs']);
            }

            // docker inspect --format '{{json .State}}' for restic container state polling (init container)
            if (str_starts_with($command, "docker inspect --format '{{json .State}}'")) {
                static $resticStatePoll = 0;
                $resticStatePoll++;
                if ($resticStatePoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker kill — the poll-loop timeout cleanup
            if (str_starts_with($command, 'docker kill ')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with($server);

    return $executor;
}

/**
 * Build a BackupRunner with the new constructor signature including ComposeStagingEngine.
 */
function makeBackupRunner(ServerExecutor $executor): BackupRunner
{
    $fakeRootTree = new RootTree($executor);

    return new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
        rootTree: $fakeRootTree,
    );
}

it('happy path: completes backup with manifest populated', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // docker logs for snapshots — --summary shape the snapshot parser reads
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        // docker logs for restic stats — raw-data mode
        'docker_restic_stats_logs' => '{"total_size":525,"total_uncompressed_size":767,"compression_ratio":1.460952380952381,"compression_progress":100,"compression_space_saving":31.551499348109513,"total_blob_count":3,"snapshots_count":1}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->toBe('abc123')
        ->and($backup->manifest['snapshot']['snapshot_id'])->toBe('abc123')
        ->and($backup->manifest['snapshot']['files_new'])->toBe(5)
        ->and($backup->manifest['snapshot']['bytes_added'])->toBe(1024)
        ->and($backup->manifest['snapshot']['stored_bytes'])->toBe(525)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($backup->completed_at)->not->toBeNull();

    // Verify command sequence
    expect($executed)->toContain('docker ps -q');
    expect($executed)->toContain("docker inspect --format '{{json .}}' a1b2c3d4e5f6");
    // Dump container launched with new networking + quoting
    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    expect($dumpCmds[0])->toContain('--network container:a1b2c3d4e5f6');
    expect($dumpCmds[0])->toContain('-h 127.0.0.1');
    expect($dumpCmds[0])->toContain("-U '\\''postgres'\\''");
    expect($dumpCmds[0])->toContain("-d '\\''test'\\''");
    // restic cat config
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'cat config'))->count())->toBe(1);
    // restic init (specifically the restic init subcommand, not container names)
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_ends_with(trim($c), 'init'))->count())->toBe(1);
    // restic backup launch
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'))->count())->toBe(1);
    // restic snapshots launch (for snapshotPaths) — must carry --summary
    $snapCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'snapshots') && str_contains($c, '--json'))->values()->all();
    expect($snapCmds)->toHaveCount(1);
    expect($snapCmds[0])->toContain('--summary');
    // restic stats launch (for snapshotFootprint)
    $statsCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'stats') && str_contains($c, '--mode raw-data') && str_contains($c, '--json'))->values()->all();
    expect($statsCmds)->toHaveCount(1);
    expect($statsCmds[0])->toContain('abc123');
    // Polling — backup restic container polls (not probe/init stratum-restic-init- or snapshots or stats)
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, 'stratum-restic-') && ! str_contains($c, 'stratum-restic-init-') && ! str_contains($c, 'stratum-restic-snap-') && ! str_contains($c, 'stratum-restic-stats-'))->count())->toBe(2);
    // Snapshots container polling
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, 'stratum-restic-snap-'))->count())->toBe(2);
    // Stats container polling
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, 'stratum-restic-stats-'))->count())->toBe(2);
    // docker logs (1 for init container, 1 for backup container, 1 for snapshots container, 1 for stats container, 1 for progress tail)
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker logs') && str_contains($c, 'stratum-restic-'))->count())->toBe(5);
    // cleanup (probe rm, init rm, backup start rm, backup end rm, snapshots start rm, snapshots end rm, stats start rm, stats end rm)
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f stratum-restic-'))->count())->toBe(10);
    expect(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm') && str_contains($c, '/dumps'))->count())->toBe(1);
    expect(collect($executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm') && str_contains($c, '/compose'))->count())->toBe(1);
});

it('compose staging base-dir failure fails the run after dumps, before restic', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525,"total_uncompressed_size":767,"compression_ratio":1.460952380952381,"compression_progress":100,"compression_space_saving":31.551499348109513,"total_blob_count":3,"snapshots_count":1}',
        'compose_mkdir' => new CommandResult(1, '', "mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Permission denied"),
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Failed to create base staging directory');
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('Failed to create base staging directory')
        ->and($backup->manifest['error'])->toContain("mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Permission denied")
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and(collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-restic-'))->count())->toBe(0);
});

it('staging boundary prep failure fails the run before any host container launches', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525,"total_uncompressed_size":767,"compression_ratio":1.460952380952381,"compression_progress":100,"compression_space_saving":31.551499348109513,"total_blob_count":3,"snapshots_count":1}',
        'root_tree_prepare' => new CommandResult(1, '', 'docker: Error response from daemon'),
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Failed to prepare the staging boundary');
    }

    $backup = Backup::where('server_id', $server->id)->latest()->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('Failed to prepare the staging boundary')
        ->and($backup->manifest['error'])->toContain('/'.$server->id.'/'.$backup->id);
    expect(collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker ps -q'))->count())->toBe(0)
        ->and(collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->count())->toBe(0);
});

it('compose-labelled postgres container yields manifest db_dumps entry with real container_name, service, and compose_project', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "abc123\n",
        'docker_inspect' => <<<'JSON'
{"Id":"abc123","Name":"/myproject-db-1","Config":{"Hostname":"myproject-db-1","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"myproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('myproject-db-1')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('db')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('myproject');
});

it('unlabelled container yields empty strings for service and compose_project in manifest db_dumps entry', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "abc123\n",
        'docker_inspect' => <<<'JSON'
{"Id":"abc123","Name":"/standalone-postgres","Config":{"Hostname":"standalone-postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('standalone-postgres')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('');
});

it('skipped dump entry carries container_name, service, and compose_project', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Postgres container missing POSTGRES_PASSWORD - will be skipped
    $config = [
        'docker_ps' => "abc123\n",
        'docker_inspect' => <<<'JSON'
{"Id":"abc123","Name":"/myproject-db-1","Config":{"Hostname":"myproject-db-1","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"myproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('All detected database dumps failed or were skipped');
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    // Backup fails because all dumps are skipped, but the manifest should still have the entry
    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('skipped')
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('myproject-db-1')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('db')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('myproject')
        ->and($backup->manifest['db_dumps'][0]['reason'])->toBe('No derivable credentials from container env');
});

it('restic stats timeout: backup completes with stored_bytes null', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 1]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // docker logs for snapshots
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        // stats container never exits (simulates timeout)
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        // stats container always reports running
        'stats_poll_never_exits' => true,
        // With a parseable payload and a container that never exits, the stored_bytes null assertion can then only pass through the timed_out path
        'docker_restic_stats_logs' => '{"total_size":999}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->toBe('abc123')
        ->and($backup->manifest['snapshot']['stored_bytes'])->toBeNull()
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok');

    // Verify stats container was launched and cleaned up
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'stats') && str_contains($c, '--mode raw-data') && str_contains($c, '--json'))->count())->toBe(1);
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f stratum-restic-stats-'))->count())->toBe(2);
});

it('restic stats non-zero exit: backup completes with stored_bytes null', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // docker logs for snapshots
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        // stats container exits with error
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        'docker_restic_stats_logs' => "Fatal: snapshot not found\n",
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->toBe('abc123')
        ->and($backup->manifest['snapshot']['stored_bytes'])->toBeNull()
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok');
});

it('restic stats malformed output: backup completes with stored_bytes null', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // docker logs for snapshots
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        // stats container returns malformed JSON (no total_size)
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        'docker_restic_stats_logs' => '{"total_uncompressed_size":767}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->toBe('abc123')
        ->and($backup->manifest['snapshot']['stored_bytes'])->toBeNull()
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok');
});

it('pre-creates the dumps staging directory before launching dump containers', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // Find the index of the RootTree preparation command for the per-backup run dir
    $prepIndex = null;
    $dumpRunIndex = null;
    $composeMkdirIndex = null;
    foreach ($executed as $index => $command) {
        if ($prepIndex === null && str_contains($command, '--entrypoint sh')) {
            $prepIndex = $index;
            $prepCommand = $command;
        }
        if ($dumpRunIndex === null && str_starts_with($command, 'docker run -d --name stratum-dump-')) {
            $dumpRunIndex = $index;
        }
        if ($composeMkdirIndex === null && str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
            $composeMkdirIndex = $index;
        }
    }

    // Assert preparation was called
    expect($prepIndex)->not->toBeNull();
    // Prepare targets the per-backup run dir, not the dumps leaf
    expect($prepCommand)->toContain('/'.$server->id.'/'.$backup->id)
        ->and($prepCommand)->not->toContain('/dumps');
    // Assert dump container was launched
    expect($dumpRunIndex)->not->toBeNull();
    // Assert preparation comes before the first dump container launch
    expect($prepIndex)->toBeLessThan($dumpRunIndex);
    // Compose staging mkdir runs after the prepare, under the user-owned run dir
    expect($composeMkdirIndex)->not->toBeNull();
    expect($prepIndex)->toBeLessThan($composeMkdirIndex);
});

it('two same-image postgres containers produce two distinct dump files, both ok', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nb2c3d4e5f6a1\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"b2c3d4e5f6a1","Name":"/postgres2","Config":{"Hostname":"postgres2","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $dumps = $backup->manifest['db_dumps'];
    expect($dumps)->toHaveCount(2)
        ->and($dumps[0]['status'])->toBe('ok')
        ->and($dumps[1]['status'])->toBe('ok')
        ->and($dumps[0]['dump_path'])->toEndWith('/postgres.dump')
        ->and($dumps[1]['dump_path'])->toEndWith('/postgres2.dump');

    // Sidecar containers are named after the TARGET container, not the shared
    // image slug — two same-slug sidecars must not collide (the second's
    // pre-clean `docker rm -f` would kill the first mid-dump).
    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(2);
    expect(collect($dumpCmds)->some(fn ($c) => str_contains($c, '-f /dumps/postgres.dump')))->toBeTrue();
    expect(collect($dumpCmds)->some(fn ($c) => str_contains($c, '-f /dumps/postgres2.dump')))->toBeTrue();
    preg_match('/--name (\S+)/', $dumpCmds[0], $m1);
    preg_match('/--name (\S+)/', $dumpCmds[1], $m2);
    expect($m1[1])->not->toBe($m2[1]);
});

it('shell-quote injection payload in POSTGRES_USER stays inert in the dump command', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=x'; touch /tmp/pwned; #","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    // The -U value starts INSIDE the outer shell-quoted sh -c payload
    expect($dumpCmds[0])->toContain('sh -c \'pg_dump -h 127.0.0.1 -U ');
    // The payload made it into the command (dropping the env would also pass otherwise)
    expect($dumpCmds[0])->toContain('touch /tmp/pwned');
    // Unquoted interpolation would have produced this executable separator
    expect($dumpCmds[0])->not->toContain("-U x'; touch");
    // The dump still completes — quoting kept the payload inert
    expect($backup->manifest['db_dumps'][0]['status'])->toBe('ok');
});

it('dump command joins the target network namespace in every docker network mode', function (string $networkMode): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<JSON
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"{$networkMode}"}}
JSON,
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    expect($dumpCmds[0])->toContain('--network container:a1b2c3d4e5f6');
    expect($dumpCmds[0])->toContain('-h 127.0.0.1');
    expect($backup->manifest['db_dumps'][0]['status'])->toBe('ok');
})->with([
    'bridge' => 'bridge',
    'user-defined network' => 'customnet',
    'host' => 'host',
]);

it('dump poll timeout is reported distinctly, not as an exit-code failure', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 2]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $databases = [
        [
            'container_name' => 'postgres',
            'container_id' => 'a1b2c3d4e5f6',
            'slug' => 'postgres',
            'engine' => 'postgres',
            'image_base' => 'postgres',
            'env' => ['POSTGRES_USER' => 'postgres', 'POSTGRES_DB' => 'test', 'POSTGRES_PASSWORD' => 'secret', 'network_mode' => 'bridge'],
            'network_mode' => 'bridge',
            'service' => '',
            'compose_project' => '',
        ],
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, '{"Running":true,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, "pg_dump: still working...\n");
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $engine = new DatabaseDumpEngine($executor);
    $results = $engine->runDumps($server, 1, '/var/tmp/stratum/1/1/dumps', $databases);

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['reason'])->toContain('timed out after 2s')
        ->and($results[0]['reason'])->not->toContain('exit code');
});

/*
|--------------------------------------------------------------------------
| Job-outcome audit entries (16l)
|--------------------------------------------------------------------------
|
| Drives the real BackupRunner and reads the audit row the run produced.
| The FAILURE arm that goes through the real job handle() lives in
| RunBackupPlanJobTest; this covers the runner's own terminal writes.
|
*/

it('a COMPLETED backup writes one SUCCESS audit row, attributed to the server owner', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);
    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $log = AuditLog::where('action', AuditAction::BACKUP_RUN)->sole();

    expect($log->result)->toBe(AuditResult::SUCCESS)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->resource_type)->toBe(Backup::class)
        ->and($log->resource_id)->toBe($backup->id)
        ->and($log->resource_label)->toBe("Backup #{$backup->id} for {$server->name}")
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['plan_id'])->toBe($plan->id)
        ->and($log->context['repository_id'])->toBe($backup->repository_id)
        ->and($log->context)->not->toHaveKey('error');
});

it('a backup that fails mid-run writes one FAILURE audit row from the runner catch', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":1}',
        'docker_logs' => "Fatal: repository does not exist\n",
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable) {
        // expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();
    expect($backup->status)->toBe(BackupStatus::FAILED);

    $log = AuditLog::where('action', AuditAction::BACKUP_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->user_id)->toBe($server->user_id)
        ->and($log->resource_id)->toBe($backup->id)
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['plan_id'])->toBe($plan->id)
        ->and($log->context['repository_id'])->toBe($backup->repository_id)
        ->and($log->context['error'])->toBe($backup->manifest['error']);
});

it('restic non-zero exit: marks FAILED with error from docker logs', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":1}',
        'docker_logs' => "Fatal: repository does not exist\n",
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable) {
        // Expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('repository does not exist');
});

it('max run timeout: kills container and marks FAILED', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 1]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                // Always return running to trigger timeout
                return new CommandResult(0, $config['docker_inspect_state_running']);
            }
            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable) {
        // Expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('timed out');
});

it('already RUNNING row: refuses to start (no commands dispatched)', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create a RUNNING backup
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected LogicException');
    } catch (LogicException $e) {
        expect($e->getMessage())->toContain('RUNNING backup already exists');
    }
});

it('adopts the QUEUED row handed off by the dispatch site: RUNNING in flight, no second row', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Exactly what the dispatch site (runBackupNow) writes before dispatching:
    // a QUEUED row with no started_at.
    $queued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $executed = [];
    $inFlightStatus = null;
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$inFlightStatus, $queued): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            // The first host command of a run happens after the row is adopted —
            // observe the row mid-flight, not just at the end.
            $inFlightStatus ??= Backup::find($queued->id)?->status;

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, 'init-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snapshots-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;

                return new CommandResult(0, $initPoll === 1
                    ? '{"Running":true,"ExitCode":0}'
                    : ($initPoll === 2 ? '{"Running":false,"ExitCode":1}' : '{"Running":false,"ExitCode":0}'));
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;

                return new CommandResult(0, $resticPoll === 1
                    ? '{"Running":true,"ExitCode":0}'
                    : '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '[]');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with(Mockery::on(fn ($disconnected) => $disconnected->id === $server->id));

    $runner = makeBackupRunner($executor);

    // The real job seam carries the row identity from the dispatch into the runner.
    (new RunBackupPlanJob($plan->id, $destination->id, $queued->id))->handle($runner);

    // Adopted, not created: the row was RUNNING by the time host work began.
    expect($inFlightStatus)->toBe(BackupStatus::RUNNING);

    $rows = Backup::where('server_id', $server->id)
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($queued->id)
        ->and($rows->first()->status)->toBe(BackupStatus::COMPLETED)
        ->and($rows->first()->started_at)->not->toBeNull()
        ->and($rows->first()->snapshot_id)->toBe('abc123');
});

it('a QUEUED row for the same server/destination blocks a second run', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected LogicException');
    } catch (LogicException $e) {
        expect($e->getMessage())->toContain('QUEUED or RUNNING backup already exists');
    }

    // The guard refuses the run — it does not adopt or consume someone else's QUEUED row.
    $rows = Backup::where('server_id', $server->id)
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->status)->toBe(BackupStatus::QUEUED)
        ->and($rows->first()->started_at)->toBeNull();
});

it('refuses to adopt a handed-off row that is not QUEUED', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $running = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan, $running);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not QUEUED')
            ->and($e->getMessage())->toContain('refusing to adopt');
    }
});

it('plan not finalized: throws InvalidArgumentException', function (): void {
    [$server, $destination] = createBackupTestFixtures();

    $unfinalizedPlan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => null,
        'blocked_reason' => 'Blocked by 1 path(s): /unknown',
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $unfinalizedPlan);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('not finalized');
    }
});

it('every DB dump failed/skipped: marks FAILED', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // Dump container launch - simulate failure
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(1, 'failed to start');
            }
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('All detected database dumps failed or were skipped');
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);
});

it('all DB dumps skipped (no credentials): marks FAILED', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nf6e5d4c3b2a1\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"f6e5d4c3b2a1","Name":"/mysql","Config":{"Hostname":"mysql","Image":"mysql:8.0","Labels":{},"Env":["MYSQL_USER=user","MYSQL_DATABASE=db"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // No dump containers launched because no credentials derivable
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('All detected database dumps failed or were skipped');
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);
});

it('RESTIC_PASSWORD via env never appears in argv', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, ''),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        'docker_logs' => <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, $config['docker_restic_stats_logs']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['docker_logs']);
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // Assert RESTIC_PASSWORD travels only via docker -e env, never as restic CLI arg
    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);
    $password = $repository->repository_password;
    foreach ($executed as $command) {
        // Only check restic commands (they contain 'restic/restic')
        // (--entrypoint rm/sh excluded: the RootTree boundary container reuses the restic image for mkdir/chown and carries no repository env by design)
        if (str_contains($command, 'restic/restic') && ! str_contains($command, '--entrypoint rm') && ! str_contains($command, '--entrypoint sh')) {
            // The password should appear in docker -e flag (env var), not in restic subcommand
            expect($command)->toContain('-e RESTIC_PASSWORD='); // passed via docker env
            // But never as restic --password argument
            expect($command)->not->toContain("--password {$password}");
            expect($command)->not->toContain('--password='.$password);
            expect($command)->not->toContain("-p {$password}");
            expect($command)->not->toContain('-p='.$password);
        }
    }
});

it('unparseable restic JSON manifest: marks FAILED', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, ''),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        // Malformed JSON output - no valid summary line
        'docker_logs' => "not json at all\njust random text\nno valid json here\n",
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['docker_logs']);
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('no summary found');
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);
});

it('partial dump failure: completes with warnings in manifest', function (): void {
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nf6e5d4c3b2a1\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"f6e5d4c3b2a1","Name":"/mysql","Config":{"Hostname":"mysql","Image":"mysql:8.0","Labels":{},"Env":["MYSQL_USER=user","MYSQL_DATABASE=db","MYSQL_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, ''),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        'docker_logs' => <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // First dump container (postgres) - succeeds
            if (str_contains($command, 'stratum-dump-') && str_contains($command, 'postgres')) {
                if (str_starts_with($command, 'docker run -d')) {
                    return new CommandResult(0, 'dump-container-1');
                }
                if (str_contains($command, 'docker inspect')) {
                    static $poll = 0;

                    return new CommandResult(0, $poll++ === 0 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
                }
                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, '');
                }
                if (str_contains($command, 'test -f')) {
                    return new CommandResult(0, "OK\n");
                }
                if (str_contains($command, 'docker rm -f')) {
                    return new CommandResult(0, '');
                }
            }
            // Second dump container (mysql) - fails
            if (str_contains($command, 'stratum-dump-') && str_contains($command, 'mysql')) {
                if (str_starts_with($command, 'docker run -d')) {
                    return new CommandResult(1, 'failed to start');
                }
                if (str_contains($command, 'docker rm -f')) {
                    return new CommandResult(0, '');
                }
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;

                return new CommandResult(0, $resticPoll === 1 ? $config['docker_inspect_state_running'] : $config['docker_inspect_state_stopped']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, $config['docker_restic_stats_logs']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['docker_logs']);
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }
            // test -f for dump file verification (run after dump container finishes)
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }

            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll1 = 0;
                $integrityPoll1++;
                if ($integrityPoll1 === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(2)
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($backup->manifest['db_dumps'][1]['status'])->toBe('failed');
});

it('restic backup and forget commands include --host stratum-<serverId>', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, ''),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        'docker_logs' => <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    $backupPhase = true;
    $resticPoll = 0;
    $forgetPoll = 0;
    $snapshotsPoll = 0;
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$backupPhase, &$resticPoll, &$forgetPoll, &$snapshotsPoll): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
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

            // docker ps -q
            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }

            // docker inspect --format '{{json .}}' for container detection
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }

            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }

            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }

            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }

            // restic forget launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'forget --keep-daily')) {
                return new CommandResult(0, 'forget-container-id');
            }

            // docker inspect state for snapshots container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                $snapshotsPoll++;
                if ($snapshotsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for stats container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for restic backup container (polling)
            if ($backupPhase && str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-forget-') && ! str_contains($command, 'stratum-restic-snap-')) {
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker inspect state for restic forget container (polling)
            if (! $backupPhase && str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-forget-')) {
                $forgetPoll++;
                if ($forgetPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker logs for stats - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, $config['docker_restic_stats_logs']);
            }

            // docker logs for backup
            if ($backupPhase && str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-forget-') && ! str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_logs']);
            }

            // docker logs for forget
            if (! $backupPhase && str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-forget-')) {
                return new CommandResult(0, '[{"tags":[],"host":"web01","paths":["/data"],"keep":[],"remove":[{"id":"snap1"}]}]');
            }

            // docker rm -f snapshots container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f stats container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f restic backup container
            if ($backupPhase && str_contains($command, 'docker rm -f stratum-restic-') && ! str_contains($command, 'stratum-restic-forget-') && ! str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f restic forget container
            if (! $backupPhase && str_contains($command, 'docker rm -f stratum-restic-forget-')) {
                return new CommandResult(0, '');
            }

            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // Assert backup command contains --host stratum-<serverId>
    $backupCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmds->count())->toBe(1);
    $backupCmd = $backupCmds->first();
    expect($backupCmd)->toContain("--host 'stratum-{$server->getKey()}'");

    // Now test forget command
    $backupPhase = false;
    $executed = [];

    $runner->forget($server, $destination, 7, 4, 12, BackupRepository::firstOrCreate(['backup_destination_id' => $destination->id, 'server_id' => $server->id], ['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'server-'.$server->id, 'repository_password' => 'password', 'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12]));

    // forget does not filter by host in v1 (host arg is null)
    $forgetCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'forget --keep-daily'));
    expect($forgetCmds->count())->toBe(1);
});

it('successful probe (exit 0) skips init entirely', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $resticRepo = new ResticRepository;
    $repoConfig = $resticRepo->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'password']), fn ($r) => $r->setRelation('destination', $destination)));

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $poll = 0;
                $poll++;
                if ($poll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                // probe exited 0 → repo exists, skip init
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->never();

    $resticWrapper = new ResticWrapper($executor);
    $resticWrapper->initIfNeeded($server, $repoConfig['env']);

    // Assert no restic init command was built/executed
    $initCommands = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_ends_with(trim($c), 'init'));
    expect($initCommands)->toHaveCount(0);
    // Assert probe cat config was called exactly once
    expect(collect($executed)->filter(fn ($c) => str_contains($c, 'cat config')))->toHaveCount(1);

    // Cleanup: probe container launched must be cleaned up after it exits
    $launchedProbe = collect($executed)
        ->filter(fn ($c) => str_contains($c, 'docker run -d --name stratum-restic-init-') && str_contains($c, 'cat config'))
        ->map(fn ($c) => Str::match('/^docker run -d --name (\S+)/', $c))
        ->first();
    expect($launchedProbe)->not->toBeNull();

    $rmIndex = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_starts_with($x[1], "docker rm -f {$launchedProbe}"))->last()[0] ?? null;
    expect($rmIndex)->not->toBeNull();

    $inspectIndices = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker inspect --format') && str_contains($x[1], $launchedProbe))->pluck(0)->all();
    expect($inspectIndices)->not->toBeEmpty();
    $lastInspect = max($inspectIndices);
    expect($rmIndex)->toBeGreaterThan($lastInspect);
});

it('failed probe (non-zero) triggers init', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $resticRepo = new ResticRepository;
    $repoConfig = $resticRepo->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'password']), fn ($r) => $r->setRelation('destination', $destination)));

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $poll = 0;
                $poll++;
                if ($poll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($poll === 2) {
                    return new CommandResult(0, '{"Running":false,"ExitCode":1}');
                }
                if ($poll === 3) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                // init succeeded
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, 'init-container-id');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->never();

    $resticWrapper = new ResticWrapper($executor);
    $resticWrapper->initIfNeeded($server, $repoConfig['env']);

    // Assert init was triggered after probe failure
    $initCommands = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_ends_with(trim($c), 'init'));
    expect($initCommands)->toHaveCount(1);

    // Cleanup: both probe and init containers launched must be cleaned up after they exit
    $launched = collect($executed)
        ->filter(fn ($c) => str_contains($c, 'docker run -d --name stratum-restic-init-'))
        ->map(fn ($c) => Str::match('/^docker run -d --name (\S+)/', $c))
        ->values()
        ->all();
    expect($launched)->toHaveCount(2);

    $probeName = collect($launched)->first(fn ($name) => collect($executed)->contains(fn ($c) => str_contains($c, "docker run -d --name {$name}") && str_contains($c, 'cat config')));
    $initName = collect($launched)->first(fn ($name) => $name !== $probeName);

    $rmProbe = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_starts_with($x[1], "docker rm -f {$probeName}"))->last()[0] ?? null;
    expect($rmProbe)->not->toBeNull();
    $inspectProbe = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker inspect --format') && str_contains($x[1], $probeName))->pluck(0)->all();
    expect($inspectProbe)->not->toBeEmpty();
    expect($rmProbe)->toBeGreaterThan(max($inspectProbe));

    $rmInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_starts_with($x[1], "docker rm -f {$initName}"))->last()[0] ?? null;
    expect($rmInit)->not->toBeNull();
    $inspectInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker inspect --format') && str_contains($x[1], $initName))->pluck(0)->all();
    expect($inspectInit)->not->toBeEmpty();
    expect($rmInit)->toBeGreaterThan(max($inspectInit));
    $logsInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker logs') && str_contains($x[1], $initName))->pluck(0)->all();
    expect($logsInit)->not->toBeEmpty();
    expect($rmInit)->toBeGreaterThan(max($logsInit));
});

it('failed init throws immediately with captured error', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $resticRepo = new ResticRepository;
    $repoConfig = $resticRepo->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'password']), fn ($r) => $r->setRelation('destination', $destination)));

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $poll = 0;
                $poll++;
                if ($poll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($poll === 2) {
                    return new CommandResult(0, '{"Running":false,"ExitCode":1}');
                }
                if ($poll === 3) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                // init failed
                return new CommandResult(0, '{"Running":false,"ExitCode":1}');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, 'init-container-id');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, 'Fatal: unable to open config file: permission denied\n');
            }

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->never();

    $resticWrapper = new ResticWrapper($executor);

    try {
        $resticWrapper->initIfNeeded($server, $repoConfig['env']);
        $this->fail('Expected RuntimeException from failed init');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('restic init failed');
        expect($e->getMessage())->toContain('Fatal: unable to open config file');
    }

    // Cleanup: both probe and init containers launched must be cleaned up on throw path
    $launched = collect($executed)
        ->filter(fn ($c) => str_contains($c, 'docker run -d --name stratum-restic-init-'))
        ->map(fn ($c) => Str::match('/^docker run -d --name (\S+)/', $c))
        ->values()
        ->all();
    expect($launched)->toHaveCount(2);

    $probeName = collect($launched)->first(fn ($name) => collect($executed)->contains(fn ($c) => str_contains($c, "docker run -d --name {$name}") && str_contains($c, 'cat config')));
    $initName = collect($launched)->first(fn ($name) => $name !== $probeName);

    $rmProbe = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_starts_with($x[1], "docker rm -f {$probeName}"))->last()[0] ?? null;
    expect($rmProbe)->not->toBeNull();
    $inspectProbe = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker inspect --format') && str_contains($x[1], $probeName))->pluck(0)->all();
    expect($inspectProbe)->not->toBeEmpty();
    expect($rmProbe)->toBeGreaterThan(max($inspectProbe));

    $rmInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_starts_with($x[1], "docker rm -f {$initName}"))->last()[0] ?? null;
    expect($rmInit)->not->toBeNull();
    $inspectInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker inspect --format') && str_contains($x[1], $initName))->pluck(0)->all();
    expect($inspectInit)->not->toBeEmpty();
    expect($rmInit)->toBeGreaterThan(max($inspectInit));
    $logsInit = collect($executed)->map(fn ($c, $i) => [$i, $c])->filter(fn ($x) => str_contains($x[1], 'docker logs') && str_contains($x[1], $initName))->pluck(0)->all();
    expect($logsInit)->not->toBeEmpty();
    expect($rmInit)->toBeGreaterThan(max($logsInit));
});

it('orphaned RUNNING backup is reaped and new backup proceeds', function (): void {
    // Two knobs now, deliberately straddling the stale row: the reaper reads
    // `backup.reap_threshold_seconds` (2s) while ResticWrapper's poll loop reads
    // `backup.max_run_seconds` (10s) as its own wall-clock ceiling. The row aged
    // 5s therefore sits BETWEEN them — 5s > 2s reaps, 5s < 10s is nowhere near
    // the live run's budget — so this test fails if either consumer drifts onto
    // the other's knob. The 10s budget is also what keeps the live run's poll
    // loop off the wall-clock ceiling under deck load; if it ever crossed, the
    // `docker kill` assertion below would fire (a timing flake, not a reaper bug).
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create an OLD RUNNING backup (older than reap_threshold_seconds, younger
    // than the poll budget) with stale heartbeat
    $oldBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5), // 5 seconds ago (age; the reaper reads updated_at, not started_at)
        'updated_at' => now()->subSeconds(5), // stale heartbeat (> 2s reap threshold)
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_ps' => '',
        'docker_inspect' => '',
    ], true);

    $runner = makeBackupRunner($executor);

    // This should succeed because the old RUNNING backup should be reaped.
    // The throwable is captured rather than allowed to abort the test: on a
    // budget overrun the runner raises `… timed out after max run time`, and
    // that must land as the named `docker kill` assertion below — which is only
    // reachable if the test survives to it.
    $runError = null;
    try {
        $backup = $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        $runError = $e;
    }

    // Pin the run on the executor's RECORDED commands, never on the canned
    // executor's `Unexpected command` tripwire.
    //
    // 1. Zero `docker kill`: the poll loop never crossed the wall-clock ceiling
    //    above. This is the flake itself, so it is checked FIRST — before any
    //    assertion that a dead run could satisfy by accident.
    expect(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'docker kill '))->all())->toBe([]);

    // A runner error is the OTHER way this budget can bite: ResticWrapper throws
    // `… timed out after max run time` once the loop has crossed the ceiling.
    // Reported with its real message, and checked before anything that reads
    // `$backup`, so a budget overrun fails here rather than as a type error.
    expect($runError?->getMessage())->toBeNull();

    // 2. Cleanup shape, counted and canonicalised — never ordered, so command
    //    ordering can never be what fails this test. Five restic containers are
    //    launched (probe, init, backup, snapshots, stats — the canned probe exits 1, so
    //    `restic init` runs) and each is named by the `docker rm -f` that tears
    //    it down.
    $launched = collect($executed)
        ->filter(fn (string $c): bool => str_starts_with($c, 'docker run -d --name stratum-restic-'))
        ->map(fn (string $c): string => Str::match('/^docker run -d --name (\S+)/', $c))
        ->values()
        ->all();
    $cleaned = collect($executed)
        ->filter(fn (string $c): bool => str_starts_with($c, 'docker rm -f stratum-restic-'))
        ->map(fn (string $c): string => Str::match('/^docker rm -f (\S+)/', $c))
        ->values()
        ->all();

    expect($launched)->toHaveCount(5)
        // Ten cleanups for five containers: probe(2) + init(2) + backup(2) +
        // snapshots(2) + stats(2) — initIfNeeded now cleans up both containers on every path.
        ->and($cleaned)->toHaveCount(10)
        // Nothing torn down that this run did not launch, and nothing launched
        // left behind.
        ->and(array_values(array_unique($cleaned)))->toEqualCanonicalizing($launched)
        // The BACKUP container specifically is torn down on both the pre-launch
        // (ResticWrapper:110) and post-poll (:142) paths — probe cleanup and the
        // leftover sweep can no longer stand in for "the final cleanup".
        ->and(array_filter($cleaned, fn (string $name): bool => $name === "stratum-restic-{$server->id}-{$backup->id}"))->toHaveCount(2);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->id)->not->toBe($oldBackup->id);

    // Verify the old backup was reaped (marked FAILED with orphaned error)
    $reapedBackup = Backup::find($oldBackup->id);
    expect($reapedBackup->status)->toBe(BackupStatus::FAILED);
    expect($reapedBackup->completed_at)->not->toBeNull();
    expect($reapedBackup->manifest['error'])->toBe('orphaned run — process died mid-poll; auto-reaped');
});

it('reaps on its own threshold, not the raised poll budget', function (): void {
    // The independence pin: poll budget 1h, reap threshold 2s, stale row 5s.
    // The row is only 5s old, so a reaper still keyed on max_run_seconds would
    // leave it RUNNING and the one-in-flight guard would refuse this very run —
    // the row reaped at all is the assertion. 5s sits between the two knobs, and
    // the 1h budget is also why the live run's poll loop has ample headroom.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 3600,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $staleRunning = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5), // stale heartbeat (> 2s reap threshold)
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_ps' => '',
        'docker_inspect' => '',
    ], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // The live run never crossed its own (1h) wall-clock ceiling.
    expect(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'docker kill '))->all())->toBe([])
        ->and($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->id)->not->toBe($staleRunning->id);

    $reapedBackup = Backup::find($staleRunning->id);
    expect($reapedBackup->status)->toBe(BackupStatus::FAILED)
        ->and($reapedBackup->completed_at)->not->toBeNull()
        ->and($reapedBackup->manifest['error'])->toBe('orphaned run — process died mid-poll; auto-reaped');
});

it('reap threshold follows the poll budget when backup.reap_threshold_seconds is unset', function (): void {
    // The default is DYNAMIC (read-time), which is what keeps an unset key
    // byte-identical to the pre-split reaper: whichever way the knob is left,
    // `null` — the shape config/backup.php ships when the env var is absent — has
    // to yield the poll budget. Note a `config(key, default)` read cannot do this:
    // the key EXISTS with a null value, and Laravel only falls back to a default
    // for an ABSENT key.
    config(['backup.reap_threshold_seconds' => null, 'backup.max_run_seconds' => 5]);

    $server = Server::factory()->create();

    // One destination per fixture row: the partial unique index (P2-6) permits
    // only ONE in-flight row per (server, destination), so rows that must
    // coexist for threshold comparisons each get their own destination.
    [$youngDest, $staleDest, $raisedDest] = [
        BackupDestination::factory()->create(),
        BackupDestination::factory()->create(),
        BackupDestination::factory()->create(),
    ];

    // A young row (5s) against a 5s budget is borderline by design; a threshold
    // that silently collapsed to 0 would reap it and the following assertion would
    // not be reached. The row MUST exist before this first reap — without it the
    // `toBe(0)` is vacuous (reaping an empty table returns 0 under any threshold).
    // The row has a fresh updated_at (defaults to now on create) so it survives.
    $youngRow = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $youngDest)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5), // young vs the 5s budget
    ]);

    $reaped = (new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $youngDest));
    expect($reaped)->toBe(0)
        ->and(Backup::find($youngRow->id)->status)->toBe(BackupStatus::RUNNING);

    // A stranded row with BOTH started_at AND updated_at 30s ago (stale heartbeat)
    // This simulates a dead process that stopped heartbeating
    $stranded = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $staleDest)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(30), // 30s ago (> 5s budget)
        'updated_at' => now()->subSeconds(30), // stale heartbeat
    ]);
    expect((new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $staleDest)))->toBe(1)
        ->and(Backup::find($stranded->id)->status)->toBe(BackupStatus::FAILED);

    // Raising the budget while the threshold stays unset raises what counts as
    // stranded with it — the tracking semantic, unchanged by this split.
    // The row has updated_at 30s ago, but the threshold is now 3600, so it survives.
    config(['backup.max_run_seconds' => 3600]);
    $wouldHaveBeenReaped = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $raisedDest)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(30), // 30s ago, now well inside 1h
        'updated_at' => now()->subSeconds(30), // stale heartbeat but within new threshold
    ]);
    expect((new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $raisedDest)))->toBe(0)
        ->and(Backup::find($wouldHaveBeenReaped->id)->status)->toBe(BackupStatus::RUNNING);
});

it('fresh RUNNING backup still triggers LogicException guard', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]); // 10 seconds
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create a FRESH RUNNING backup (not older than max_run_seconds)
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5), // 5 seconds ago (< 10 seconds max)
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected LogicException');
    } catch (LogicException $e) {
        expect($e->getMessage())->toContain('RUNNING backup already exists');
    }
});

it('reaped row carries the orphaned manifest note', function (): void {
    // Same two knobs as the RUNNING reap test above, straddling the stale row
    // the same way: a 2s reap threshold reaps the 5s row, and the live run's poll
    // loop still gets its own 10s wall-clock ceiling (a low reap threshold used
    // to hand that run 2s of real time and flake under deck load with `docker kill`).
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create an OLD RUNNING backup with stale heartbeat (updated_at 5s ago)
    $oldBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5), // 5 seconds ago (age; the reaper reads updated_at, not started_at)
        'updated_at' => now()->subSeconds(5), // stale heartbeat (> 2s reap threshold)
        'manifest' => ['existing' => 'data'], // Start with some existing manifest data
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_ps' => '',
        'docker_inspect' => '',
    ], true);

    $runner = makeBackupRunner($executor);

    // This should succeed because the old RUNNING backup should be reaped
    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->id)->not->toBe($oldBackup->id);

    // Verify the old backup was reaped (marked FAILED with orphaned error)
    $reapedBackup = Backup::find($oldBackup->id);
    expect($reapedBackup->status)->toBe(BackupStatus::FAILED);
    expect($reapedBackup->completed_at)->not->toBeNull();
    expect($reapedBackup->manifest['error'])->toBe('orphaned run — process died mid-poll; auto-reaped');
});

it('stale QUEUED backup is reaped and new backup proceeds', function (): void {
    // Same two knobs, same straddle as the RUNNING reap test above: the reaper
    // reads `backup.reap_threshold_seconds` (2s), the live run's poll loop reads
    // `backup.max_run_seconds` (10s) as its own ceiling. The 5s-old QUEUED row
    // reaps on the threshold and leaves the live run its full 10s of headroom, so
    // a deck-load spike can never cross that ceiling and fire `docker kill`.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // A QUEUED row as the dispatch site leaves it when the job is lost (Horizon
    // restart / queue flush): started_at null, nothing completed, and the row's
    // own created_at is the only age signal — a queued row has no start time.
    $staleQueued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subSeconds(5), // 5 seconds ago (> 2s reap threshold)
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_ps' => '',
        'docker_inspect' => '',
    ], true);

    $runner = makeBackupRunner($executor);

    // This should succeed because the stale QUEUED backup should be reaped.
    // Captured, not allowed to abort: a budget overrun must fail as the named
    // `docker kill` assertion below, which is only reachable if we get there.
    $runError = null;
    try {
        $backup = $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        $runError = $e;
    }

    // Pin the run on the executor's RECORDED commands, never on the canned
    // executor's `Unexpected command` tripwire.
    //
    // 1. Zero `docker kill`: the poll loop never crossed the wall-clock ceiling
    //    above. Checked FIRST — it is the flake, and it is the precondition for
    //    every assertion below.
    expect(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'docker kill '))->all())->toBe([]);

    // A runner error is the OTHER way this budget can bite: ResticWrapper throws
    // `… timed out after max run time` once the loop has crossed the ceiling.
    // Reported with its real message, and checked before anything that reads
    // `$backup`, so a budget overrun fails here rather than as a type error.
    expect($runError?->getMessage())->toBeNull();

    // 2. Cleanup shape, counted and canonicalised — never ordered, so command
    //    ordering can never be what fails this test. Five restic containers are
    //    launched (probe, init, backup, snapshots, stats — the canned probe exits 1, so
    //    `restic init` runs) and each is named by the `docker rm -f` that tears
    //    it down.
    $launched = collect($executed)
        ->filter(fn (string $c): bool => str_starts_with($c, 'docker run -d --name stratum-restic-'))
        ->map(fn (string $c): string => Str::match('/^docker run -d --name (\S+)/', $c))
        ->values()
        ->all();
    $cleaned = collect($executed)
        ->filter(fn (string $c): bool => str_starts_with($c, 'docker rm -f stratum-restic-'))
        ->map(fn (string $c): string => Str::match('/^docker rm -f (\S+)/', $c))
        ->values()
        ->all();

    expect($launched)->toHaveCount(5)
        // Ten cleanups for five containers: probe(2) + init(2) + backup(2) +
        // snapshots(2) + stats(2) — initIfNeeded now cleans up both containers on every path.
        ->and($cleaned)->toHaveCount(10)
        // Nothing torn down that this run did not launch, and nothing launched
        // left behind.
        ->and(array_values(array_unique($cleaned)))->toEqualCanonicalizing($launched)
        // The BACKUP container specifically is torn down on both the pre-launch
        // (ResticWrapper:110) and post-poll (:142) paths — probe cleanup and the
        // leftover sweep can no longer stand in for "the final cleanup".
        ->and(array_filter($cleaned, fn (string $name): bool => $name === "stratum-restic-{$server->id}-{$backup->id}"))->toHaveCount(2);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->id)->not->toBe($staleQueued->id);

    // Verify the stale QUEUED row was reaped with the QUEUED-specific error
    $reapedBackup = Backup::find($staleQueued->id);
    expect($reapedBackup->status)->toBe(BackupStatus::FAILED);
    expect($reapedBackup->completed_at)->not->toBeNull();
    expect($reapedBackup->manifest['error'])->toBe('queued run never picked up — reaped');
});

it('fresh QUEUED backup still triggers LogicException guard', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]); // 10 seconds
    [$server, $destination, $plan] = createBackupTestFixtures();

    // A QUEUED row created 5 seconds ago (< 10 seconds max) — its job may still
    // be sitting in the queue, so the reaper must leave it alone.
    $freshQueued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subSeconds(5),
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected LogicException');
    } catch (LogicException $e) {
        expect($e->getMessage())->toContain('QUEUED or RUNNING backup already exists');
    }

    // The young row is untouched — still QUEUED, not reaped
    $untouched = Backup::find($freshQueued->id);
    expect($untouched->status)->toBe(BackupStatus::QUEUED);
    expect($untouched->completed_at)->toBeNull();
    expect($untouched->manifest)->toBeNull();
});

it('fresh heartbeat RUNNING backup survives reap even with old started_at', function (): void {
    // RED STATE FIRST: This test demonstrates the NEW behavior — a RUNNING row with
    // a FRESH updated_at (heartbeat) but an OLD started_at survives the reap.
    // Before the fix, the reaper keyed on started_at and would incorrectly reap this row.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 5,
        'backup.max_run_seconds' => 3600,
    ]);
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    // A RUNNING row with started_at 30s ago (old) but updated_at 1s ago (fresh heartbeat)
    // This simulates a long-running backup that's been heartbeating during polling
    $freshHeartbeat = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(30), // 30s ago — would be reaped by OLD reaper
        'updated_at' => now()->subSeconds(1),  // 1s ago — fresh heartbeat
    ]);

    // With the NEW reaper (keying on updated_at), this row should SURVIVE
    $reaped = (new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $destination));
    expect($reaped)->toBe(0)
        ->and(Backup::find($freshHeartbeat->id)->status)->toBe(BackupStatus::RUNNING);
});

it('stale heartbeat RUNNING backup is reaped and re-dispatch is admitted', function (): void {
    // Two knobs, deliberately straddling the stale row exactly like the pre-P1-7
    // sibling above: the reaper reads `reap_threshold_seconds` (2s) while the poll
    // loops read `max_run_seconds` (10s) as their own wall-clock ceiling, so the
    // 5s-old row sits between them — 5s > 2s reaps, 5s < 10s is nowhere near the
    // live run's budget — and this test fails if either consumer drifts onto the
    // other's knob.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // A RUNNING row with both started_at AND updated_at 5s ago (stale heartbeat)
    // This simulates a dead process that stopped heartbeating
    $staleHeartbeat = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5), // 5s ago — stale heartbeat (> 2s reap threshold)
    ]);

    // The reaper should reap this row
    $reaped = (new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $destination));
    expect($reaped)->toBe(1)
        ->and(Backup::find($staleHeartbeat->id)->status)->toBe(BackupStatus::FAILED);

    // Now a new run should be admitted (the one-in-flight guard no longer refuses)
    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_ps' => '',
        'docker_inspect' => '',
    ], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);
    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->id)->not->toBe($staleHeartbeat->id);
});

it('QUEUED handling unchanged — still keys on created_at', function (): void {
    // QUEUED rows are never adopted, so they have no heartbeat — they still key on
    // created_at. Same straddle as the RUNNING arm test above: a 2s reap threshold
    // reaps the 5s-old row, and the poll budget keeps its 10s of headroom.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $plan = BackupPlan::factory()->create(['server_id' => $server->id]);

    // A QUEUED row with created_at 5s ago (stale) but updated_at 1s ago (fresh — irrelevant for QUEUED)
    $staleQueued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subSeconds(5), // 5s ago — stale (> 2s reap threshold)
        'updated_at' => now()->subSeconds(1),  // 1s ago — fresh but IGNORED for QUEUED
    ]);

    // The reaper should reap this QUEUED row based on created_at
    $reaped = (new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $destination));
    expect($reaped)->toBe(1)
        ->and(Backup::find($staleQueued->id)->status)->toBe(BackupStatus::FAILED)
        ->and(Backup::find($staleQueued->id)->manifest['error'])->toBe('queued run never picked up — reaped');
});

it('fresh QUEUED backup with fresh created_at survives reap', function (): void {
    // A QUEUED row with created_at 1s ago (fresh) survives a 2s reap threshold,
    // while its 5s-old updated_at would be stale for the RUNNING arm — so this
    // still pins that the QUEUED arm never reads a heartbeat.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $plan = BackupPlan::factory()->create(['server_id' => $server->id]);

    $freshQueued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subSeconds(1), // 1s ago — fresh
        'updated_at' => now()->subSeconds(5), // 5s ago — stale but IGNORED for QUEUED
    ]);

    $reaped = (new StaleInFlightBackupReaper)->reap($server, backup_repository_for($server, $destination));
    expect($reaped)->toBe(0)
        ->and(Backup::find($freshQueued->id)->status)->toBe(BackupStatus::QUEUED);
});

it('a live run heartbeats its own row from every poll loop while polling', function (): void {
    // Why this test exists: the reaper's RUNNING arm keys on heartbeat age, and
    // every test above builds its rows by FACTORY — so a factory stamps
    // `updated_at` once and the heartbeat write itself is never exercised. Delete
    // both heartbeat blocks and the whole suite still passes, while the reaper
    // keys on a timestamp no live run ever touches. This test drives a real
    // `BackupRunner::run()` and counts the writes a running row receives.
    //
    // FLIP: delete the heartbeat write in DatabaseDumpEngine::pollContainer() →
    // the `stratum-dump-` bucket empties and the first count below fails. Delete
    // the same write in ResticWrapper::pollContainer() → the backup-container
    // bucket empties and the second fails. Dropping the id argument at the
    // `initIfNeeded()` / `snapshotPaths()` call sites empties their two buckets
    // (why those are `not->toBeEmpty()` rather than counted exactly).
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 5,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        // A real postgres container, so the DUMP poll loop runs at all: with no
        // DB detected, DatabaseDumpEngine's heartbeat is dead code on this path
        // and nothing here could pin it.
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ], true);

    $runner = makeBackupRunner($executor);

    // Captured LIVE rather than read afterwards: the run's own COMPLETED write
    // overwrites the same column, so a post-hoc `updated_at` read cannot tell a
    // heartbeating run from a silent one. `updated_at` alone in the SET clause
    // is the heartbeat's fingerprint — no other write in this run touches just
    // that column — and `after` records the last command dispatched when the
    // write landed, which is the `docker inspect` of the container being polled.
    $heartbeats = [];
    DB::listen(function (QueryExecuted $query) use (&$heartbeats, &$executed): void {
        if (! str_starts_with($query->sql, 'update "backups" set "updated_at" = ?')) {
            return;
        }

        $heartbeats[] = [
            'bindings' => $query->bindings,
            'after' => $executed[count($executed) - 1] ?? '',
        ];
    });

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        // The live run never crossed its own wall-clock ceiling.
        ->and(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'docker kill '))->all())->toBe([]);

    $afterDumpContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], 'stratum-dump-'))->all();
    $afterBackupContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], "stratum-restic-{$server->id}-{$backup->id}"))->all();
    $afterInitContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], 'stratum-restic-init-'))->all();
    $afterSnapshotsContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], 'stratum-restic-snap-'))->all();

    // Two heartbeats per container: the canned executor reports `Running:true` on
    // the FIRST poll of each and stopped on the second, and both loops write
    // BEFORE the round trip (so a dropped SSH session cannot skip a write — see
    // the next test), which means the iteration that observes the exit is
    // counted too.
    expect($afterDumpContainer)->toHaveCount(2)
        ->and($afterBackupContainer)->toHaveCount(2)
        ->and($afterInitContainer)->not->toBeEmpty()
        ->and($afterSnapshotsContainer)->not->toBeEmpty();

    // Every heartbeat targeted THIS run's own row — bindings are
    // [updated_at, id] — so the reaper is looking at a heartbeat that keeps
    // getting refreshed, not a write to some other row.
    expect(collect($heartbeats)->pluck('bindings.1')->all())->each->toBe($backup->getKey());
});

it('a run polling across a dropped SSH session still heartbeats its row', function (): void {
    // Why this test exists: both poll loops `continue` on a TimeoutException so a
    // flaky SSH session does not fail a live run — but the heartbeat used to sit
    // AFTER that `continue`, so every dropped round trip was an iteration that
    // refreshed nothing. A run stuck on a flapping host therefore stopped
    // looking alive and got reaped mid-run, admitting the duplicate run P1-7
    // exists to prevent. FLIP: move the heartbeat block back below the `!running`
    // return in either loop → the counts below drop to 1 and fail.
    config([
        'backup.poll_interval_ms' => 10,
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        // A real postgres container, so DatabaseDumpEngine's poll loop runs.
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // The SECOND poll round trip of each loop times out, which is the
        // iteration that used to skip the heartbeat.
        'dump_poll_times_out_once' => true,
        'restic_poll_times_out_once' => true,
    ], true);

    $runner = makeBackupRunner($executor);

    $heartbeats = [];
    DB::listen(function (QueryExecuted $query) use (&$heartbeats, &$executed): void {
        if (! str_starts_with($query->sql, 'update "backups" set "updated_at" = ?')) {
            return;
        }

        $heartbeats[] = [
            'bindings' => $query->bindings,
            'after' => $executed[count($executed) - 1] ?? '',
        ];
    });

    $backup = $runner->run($server, $destination, $plan);

    // The dropped session is retried, not fatal: the run still completes and is
    // never killed for exceeding its wall-clock ceiling.
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'docker kill '))->all())->toBe([]);

    $afterDumpContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], 'stratum-dump-'))->all();
    $afterBackupContainer = collect($heartbeats)->filter(fn (array $h): bool => str_contains($h['after'], "stratum-restic-{$server->id}-{$backup->id}"))->all();

    // Three iterations each — running, dropped session, exit observed — so three
    // heartbeats each. The heartbeat is written BEFORE the round trip, so the
    // retry iteration is covered: `toHaveCount(2)` would mean the dropped round
    // trip got no write and the row goes stale again on the next reaper pass.
    expect($afterDumpContainer)->toHaveCount(3)
        ->and($afterBackupContainer)->toHaveCount(3)
        ->and(collect($heartbeats)->pluck('bindings.1')->all())->each->toBe($backup->getKey());
});

it('sends notification when backup completes with skipped database dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Mock two database containers: one that succeeds, one that is skipped
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nf6e5d4c3b2a1\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"f6e5d4c3b2a1","Name":"/mysql","Config":{"Hostname":"mysql","Image":"mysql:8.0","Labels":{},"Env":["MYSQL_USER=user","MYSQL_DATABASE=db"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // First dump container (postgres) - will succeed
        'docker_run_dump_postgres' => new CommandResult(0, 'dump-container-id-1'),
        'docker_inspect_dump_state_postgres' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump_postgres' => '',
        'test_dump_file_postgres' => new CommandResult(0, "OK\n"),
        // Second dump container (mysql) - will be skipped due to missing MYSQL_PASSWORD
        'docker_run_dump_mysql' => new CommandResult(0, 'dump-container-id-2'),
        'docker_inspect_dump_state_mysql' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump_mysql' => '',
        'test_dump_file_mysql' => new CommandResult(0, "OK\n"),
        // Restic
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'docker_snapshots_logs' => '[]',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // Dump container launch - postgres
            if (str_starts_with($command, 'docker run -d --name stratum-dump-') && str_contains($command, 'postgres')) {
                return $config['docker_run_dump_postgres'];
            }
            // Dump container launch - mysql
            if (str_starts_with($command, 'docker run -d --name stratum-dump-') && str_contains($command, 'mysql')) {
                return $config['docker_run_dump_mysql'];
            }
            // Dump container inspect (polling) - postgres
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-') && str_contains($command, 'postgres')) {
                return new CommandResult(0, $config['docker_inspect_dump_state_postgres']);
            }
            // Dump container inspect (polling) - mysql
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-') && str_contains($command, 'mysql')) {
                return new CommandResult(0, $config['docker_inspect_dump_state_mysql']);
            }
            // Dump container logs - postgres
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-') && str_contains($command, 'postgres')) {
                return new CommandResult(0, $config['docker_logs_dump_postgres']);
            }
            // Dump container logs - mysql
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-') && str_contains($command, 'mysql')) {
                return new CommandResult(0, $config['docker_logs_dump_mysql']);
            }
            // test -f for dump file verification - postgres
            if (str_contains($command, 'test -f') && str_contains($command, '.dump') && str_contains($command, 'postgres')) {
                return $config['test_dump_file_postgres'];
            }
            // test -f for dump file verification - mysql
            if (str_contains($command, 'test -f') && str_contains($command, '.dump') && str_contains($command, 'mysql')) {
                return $config['test_dump_file_mysql'];
            }
            // Dump container cleanup
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            // docker inspect state for restic container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            // docker logs for restic
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for stats container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker logs for stats container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }

            // docker rm -f snapshots container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f stats container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f restic container
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll3 = 0;
                $integrityPoll3++;
                if ($integrityPoll3 === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    // Fake notifications to assert they are sent
    Notification::fake();

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Assert backup completed successfully (since at least one dump succeeded)
    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->manifest['db_dumps'])->toHaveCount(2);

    // Find the postgres dump result (should be ok)
    $postgresDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'postgres');
    expect($postgresDump['status'])->toBe('ok');
    expect($postgresDump)->toHaveKey('dump_path');

    // Find the mysql dump result (should be skipped)
    $mysqlDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'mysql');
    expect($mysqlDump['status'])->toBe('skipped');
    expect($mysqlDump['slug'])->toBe('mysql');
    expect($mysqlDump['reason'])->toBe('No derivable credentials from container env');

    // Assert notification was sent to the plan owner (server user)
    Notification::assertSentTo(
        $backup->server->user,
        BackupCompletedWithSkipsNotification::class
    );
});

it('notification failure does not flip a COMPLETED run to FAILED', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Mock two database containers: one that succeeds, one that is skipped
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nf6e5d4c3b2a1\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"f6e5d4c3b2a1","Name":"/mysql","Config":{"Hostname":"mysql","Image":"mysql:8.0","Labels":{},"Env":["MYSQL_USER=user","MYSQL_DATABASE=db"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_run_dump_postgres' => new CommandResult(0, 'dump-container-id-1'),
        'docker_inspect_dump_state_postgres' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump_postgres' => '',
        'test_dump_file_postgres' => new CommandResult(0, "OK\n"),
        'docker_run_dump_mysql' => new CommandResult(0, 'dump-container-id-2'),
        'docker_inspect_dump_state_mysql' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump_mysql' => '',
        'test_dump_file_mysql' => new CommandResult(0, "OK\n"),
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'docker_snapshots_logs' => '[]',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            if (str_starts_with($command, 'docker run -d --name stratum-dump-') && str_contains($command, 'postgres')) {
                return $config['docker_run_dump_postgres'];
            }
            if (str_starts_with($command, 'docker run -d --name stratum-dump-') && str_contains($command, 'mysql')) {
                return $config['docker_run_dump_mysql'];
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-') && str_contains($command, 'postgres')) {
                return new CommandResult(0, $config['docker_inspect_dump_state_postgres']);
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-') && str_contains($command, 'mysql')) {
                return new CommandResult(0, $config['docker_inspect_dump_state_mysql']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-') && str_contains($command, 'postgres')) {
                return new CommandResult(0, $config['docker_logs_dump_postgres']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-') && str_contains($command, 'mysql')) {
                return new CommandResult(0, $config['docker_logs_dump_mysql']);
            }
            if (str_contains($command, 'test -f') && str_contains($command, '.dump') && str_contains($command, 'postgres')) {
                return $config['test_dump_file_postgres'];
            }
            if (str_contains($command, 'test -f') && str_contains($command, '.dump') && str_contains($command, 'mysql')) {
                return $config['test_dump_file_mysql'];
            }
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll = 0;
                $integrityPoll++;
                if ($integrityPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    Log::spy();

    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('send')->once()->andThrow(new RuntimeException('mailer boom'));
    app()->instance(Dispatcher::class, $dispatcher);

    $runner = makeBackupRunner($executor);

    try {
        $backup = $runner->run($server, $destination, $plan);
    } catch (Throwable) {
        // Red (pre-fix): notification failure propagates and flips the row.
    }

    $backup ??= Backup::where('server_id', $server->id)->latest()->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    Log::shouldHaveReceived('warning')
        ->withArgs(function ($message) use ($backup) {
            return str_contains((string) $message, 'skipped-dump notification')
                && str_contains((string) $message, (string) $backup->id);
        });
});
it('does not send notification when backup completes without skipped database dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Mock a postgres container with full credentials (should succeed, not be skipped)
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // Dump container launch - will succeed
        'docker_run_dump' => new CommandResult(0, 'dump-container-id'),
        'docker_inspect_dump_state' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump' => '',
        'test_dump_file' => new CommandResult(0, "OK\n"),
        // Restic snapshots (snapshotPaths)
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'docker_snapshots_logs' => '[]',
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // Dump container launch
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return $config['docker_run_dump'];
            }
            // Dump container inspect (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, $config['docker_inspect_dump_state']);
            }
            // Dump container logs
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, $config['docker_logs_dump']);
            }
            // test -f for dump file verification
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return $config['test_dump_file'];
            }
            // Dump container cleanup
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for stats container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker logs for stats container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }

            // docker rm -f snapshots container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f stats container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }

            // docker inspect state for restic container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            // docker logs for restic
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            // docker rm -f restic container
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll2 = 0;
                $integrityPoll2++;
                if ($integrityPoll2 === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    // Fake notifications to assert none are sent
    Notification::fake();

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Assert backup completed successfully with no skipped dumps
    expect($backup->status)->toBe(BackupStatus::COMPLETED);
    expect($backup->manifest['db_dumps'])->toHaveCount(1);
    expect($backup->manifest['db_dumps'][0]['status'])->toBe('ok');
    expect($backup->manifest['db_dumps'][0]['slug'])->toBe('postgres');

    // Assert no notification was sent (since there were no skipped dumps)
    Notification::assertNothingSent();
});

it('does not send notification when backup fails', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Mock a postgres container missing POSTGRES_PASSWORD AND make restic fail
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // Dump container launch - will be skipped due to missing POSTGRES_PASSWORD
        'docker_run_dump' => new CommandResult(0, 'dump-container-id'),
        'docker_inspect_dump_state' => '{"Running":false,"ExitCode":0}',
        'docker_logs_dump' => '',
        'test_dump_file' => new CommandResult(0, "OK\n"),
        // Make restic fail
        'restic_backup_exit_code' => 1,
        'restic_backup_logs' => "Fatal: invalid repository\n",
    ];

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }
            // Dump container launch
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return $config['docker_run_dump'];
            }
            // Dump container inspect (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, $config['docker_inspect_dump_state']);
            }
            // Dump container logs
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, $config['docker_logs_dump']);
            }
            // test -f for dump file verification
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return $config['test_dump_file'];
            }
            // Dump container cleanup
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                // Make restic fail
                if (str_contains($command, 'restic backup') && ! str_contains($command, '--json')) {
                    return new CommandResult($config['restic_backup_exit_code'], '');
                }

                return new CommandResult(0, 'container-id-123');
            }
            // docker inspect state for restic container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, $config['restic_backup_exit_code'] === 0
                    ? '{"Running":false,"ExitCode":0}'
                    : '{"Running":false,"ExitCode":1}');
            }
            // docker logs for restic
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['restic_backup_logs']);
            }
            // docker rm -f restic container
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    // Fake notifications to assert none are sent
    Notification::fake();

    $runner = makeBackupRunner($executor);

    try {
        $runner->run($server, $destination, $plan);
        $this->fail('Expected RuntimeException');
    } catch (Throwable) {
        // Expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    // Assert backup failed
    expect($backup->status)->toBe(BackupStatus::FAILED);

    // Assert no notification was sent
    Notification::assertNothingSent();
});

it('disjoint included paths pass through untouched', function (): void {
    [$server, $destination, $plan, $app, $storageItem, $planItem] = createBackupTestFixtures();

    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app-2',
    ]);
    $storageItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app2->id,
        'mount_path' => '/data',
        'host_path' => '/mnt/data/app2',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem2 = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem2->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // Both host paths pass through to restic untouched (mounts + restic args)
    $backupCmd = collect($executed)->first(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmd)->not->toBeNull()
        ->and($backupCmd)->toContain('/mnt/data/test-app')
        ->and($backupCmd)->toContain('/mnt/data/app2');
});

it('LogicException thrown when included path is a path-boundary descendant', function (): void {
    [$server, $destination, $plan, $app, $storageItem, $planItem] = createBackupTestFixtures();

    // Add a storage item with parent path /srv/data
    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app-2',
    ]);
    $storageItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app2->id,
        'mount_path' => '/data',
        'host_path' => '/srv/data',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem2 = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem2->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    // Add a storage item with child path /srv/data/db (nested under /srv/data)
    $app3 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app-3',
    ]);
    $storageItem3 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app3->id,
        'mount_path' => '/data',
        'host_path' => '/srv/data/db',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem3 = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem3->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $caught = null;
    try {
        $runner->run($server, $destination, $plan);
    } catch (LogicException $e) {
        $caught = $e;
    }

    // The guard must fire before any host work: no discovery, no container launch, no restic —
    // and the RootTree staging-tree preparation (a docker run --entrypoint sh) counts as host
    // work too. The preparation must not run before the plan-boundary guard.
    // (Do NOT assert $executed is empty — the finally staging cleanup emits one rm -rf.)
    $hostWork = collect($executed)->filter(
        fn ($c) => (str_starts_with($c, 'docker ps')
            || str_starts_with($c, 'docker run')
            || str_contains($c, 'restic'))
            && ! str_contains($c, '--entrypoint rm')
    );
    expect($hostWork)->toBeEmpty();

    // The created row is FAILED, with an actionable error naming both paths
    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('/srv/data/db')
        ->and($backup->manifest['error'])->toContain('/srv/data')
        ->and($backup->manifest['error'])->toEndWith('included path /srv/data');

    if ($caught === null) {
        $this->fail('Expected LogicException');
    }
    expect($caught->getMessage())->toContain('/srv/data/db')
        ->and($caught->getMessage())->toContain('/srv/data')
        ->and($caught->getMessage())->toEndWith('included path /srv/data');
});

it('path-boundary negative: /srv/data vs /srv/database share a plain prefix but are not nested', function (): void {
    [$server, $destination, $plan, $app, $storageItem, $planItem] = createBackupTestFixtures();

    // Spec counter-example: a plain character prefix is NOT a path-boundary descendant
    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app-2',
    ]);
    $storageItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app2->id,
        'mount_path' => '/data',
        'host_path' => '/srv/data',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem2 = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem2->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $app3 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app-3',
    ]);
    $storageItem3 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app3->id,
        'mount_path' => '/data',
        'host_path' => '/srv/database',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem3 = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem3->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    // Passes through without a throw — the boundary logic itself under test
    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $backupCmd = collect($executed)->first(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmd)->toContain("'/srv/data'")
        ->and($backupCmd)->toContain("'/srv/database'");
});

it('backup run refreshes captured runtime_env from docker inspect', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Pre-create an Application with old runtime_env
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'postgres',
        'runtime_env' => ['OLD_VAR=old_value'],
    ]);

    // docker ps -q returns two containers (known + unknown), docker inspect returns NEW env for both
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\nunknown123\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret","NEW_VAR=new_value"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"unknown123","Name":"/unknown-container","Config":{"Hostname":"unknown","Image":"nginx:latest","Labels":{},"Env":["NGINX_VAR=nginx_value"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // The known Application's runtime_env should be updated to the NEW env from inspect
    $app->refresh();
    expect($app->runtime_env)->toContain('POSTGRES_USER=postgres')
        ->and($app->runtime_env)->toContain('POSTGRES_DB=test')
        ->and($app->runtime_env)->toContain('POSTGRES_PASSWORD=secret')
        ->and($app->runtime_env)->toContain('NEW_VAR=new_value')
        ->and($app->runtime_env)->not->toContain('OLD_VAR=old_value');

    // The unknown container must NOT create a new Application row (discovery owns creation)
    $unknownApp = Application::where('server_id', $server->id)
        ->where('container_name', 'unknown-container')
        ->first();
    expect($unknownApp)->toBeNull();
});

it('backup run completes successfully even when refresh docker ps fails', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Pre-create an Application with existing runtime_env
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'postgres',
        'runtime_env' => ['EXISTING_VAR=existing_value'],
    ]);

    // docker ps -q fails on first call (refresh), succeeds on second (detectDatabases)
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $psCalls = 0;
    $inspectCalls = 0;

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$psCalls, &$inspectCalls): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                $psCalls++;
                // First call (refresh) FAILS, second call (detectDatabases) succeeds
                if ($psCalls === 1) {
                    return new CommandResult(1, 'permission denied');
                }

                return new CommandResult(0, "a1b2c3d4e5f6\n");
            }

            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                $inspectCalls++;

                // Both refresh (if ps succeeded) and detectDatabases call inspect
                // Since refresh ps failed, refresh won't call inspect
                // This is the detectDatabases call
                return new CommandResult(0, <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON);
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, '{"Running":false,"ExitCode":1}');
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snapshots-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '[]');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;
                if ($dumpPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll = 0;
                $integrityPoll++;
                if ($integrityPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            // docker inspect --format '{{json .State}}' for restic container state polling
            if (str_starts_with($command, "docker inspect --format '{{json .State}}'")) {
                static $resticStatePoll = 0;
                $resticStatePoll++;
                if ($resticStatePoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }
            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Backup should complete successfully despite refresh failure
    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // The Application's runtime_env should remain UNCHANGED (old value preserved)
    $app->refresh();
    expect($app->runtime_env)->toContain('EXISTING_VAR=existing_value');
});

it('backup run completes successfully even when refresh docker inspect fails', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Pre-create an Application with existing runtime_env
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'postgres',
        'runtime_env' => ['EXISTING_VAR=existing_value'],
    ]);

    // docker ps -q succeeds, but docker inspect fails on first call (refresh)
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $psCalls = 0;
    $inspectCalls = 0;

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$psCalls, &$inspectCalls): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ps -q')) {
                $psCalls++;

                // Both refresh and detectDatabases call docker ps -q - both succeed
                return new CommandResult(0, "a1b2c3d4e5f6\n");
            }

            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                $inspectCalls++;
                // First call (refresh) FAILS, second call (detectDatabases) succeeds
                if ($inspectCalls === 1) {
                    return new CommandResult(1, 'inspect failed');
                }

                return new CommandResult(0, <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON);
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, '{"Running":false,"ExitCode":1}');
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snapshots-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '[]');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;
                if ($dumpPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, '');
            }
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }
            if (str_contains($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }
            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll = 0;
                $integrityPoll++;
                if ($integrityPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            // docker inspect --format '{{json .State}}' for restic container state polling
            if (str_starts_with($command, "docker inspect --format '{{json .State}}'")) {
                static $resticStatePoll = 0;
                $resticStatePoll++;
                if ($resticStatePoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }
            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Backup should complete successfully despite refresh failure
    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // The Application's runtime_env should remain UNCHANGED (old value preserved)
    $app->refresh();
    expect($app->runtime_env)->toContain('EXISTING_VAR=existing_value');
});

/**
 * Compose staging integration tests at the RUNNER level.
 * These prove the manifest compose_files block and dump-skip semantics
 * using the cannedComposeBackupExecutor helper.
 */
it('manifest gains compose_files block with status verified', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create an Application with compose config files
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'compose-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml', 'docker-compose.override.yml'],
    ]);

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // Compose file reading: test -f, cat, base64 write
        'compose_test_f_ok' => new CommandResult(0, "OK\n"),
        'compose_cat_ok' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'compose_base64_write_ok' => new CommandResult(0, ''),
    ];

    $executed = [];
    $executor = cannedComposeBackupExecutor($server, $executed, $config);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['compose_files'])->toHaveCount(1)
        ->and($backup->manifest['compose_files'][0]['status'])->toBe('verified')
        ->and($backup->manifest['compose_files'][0]['project'])->toBe('myproject')
        ->and($backup->manifest['compose_files'][0]['files'])->not->toBeEmpty()
        ->and($backup->manifest['compose_files'][0]['working_dir'])->toBe('/home/user/myproject');
});

it('compose file unreadable marks the entry failed and the backup still completes', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create an Application with compose config files
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'compose-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml', 'missing.yml'],
    ]);

    $composeFileIndex = 0;

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        // Compose file reading: test -f, cat, base64 write
        'compose_test_f_ok' => new CommandResult(0, "OK\n"),
        'compose_cat_ok' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'compose_cat_fail' => new CommandResult(1, 'No such file or directory'),
        'compose_base64_write_ok' => new CommandResult(0, ''),
        // Custom handler to fail on the second compose file (missing.yml)
        'compose_cat_handler' => function ($command, $config) use (&$composeFileIndex) {
            $composeFileIndex++;
            // Fail on the second compose file (missing.yml)
            if ($composeFileIndex === 2 && str_contains($command, 'missing.yml')) {
                return $config['compose_cat_fail'];
            }

            return $config['compose_cat_ok'];
        },
    ];

    $executed = [];
    $executor = cannedComposeBackupExecutor($server, $executed, $config);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Backup still completes (dump-skip semantics — never abort the run)
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['compose_files'])->toHaveCount(1)
        ->and($backup->manifest['compose_files'][0]['status'])->toBe('failed')
        ->and($backup->manifest['compose_files'][0]['reason'])->not->toBeNull()
        ->and($backup->manifest['compose_files'][0]['reason'])->toContain('missing.yml')
        ->and($backup->manifest['compose_files'][0]['project'])->toBe('myproject');
});

/**
 * ResticWrapper::snapshotPaths() retry behavior tests.
 *
 * These test the specific retry logic for --summary flag rejection vs
 * genuine errors like locked repository.
 */
it('snapshotPaths: locked repository error throws on first attempt (no retry)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];

    // Locked repository error — should NOT retry, throw immediately
    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        // restic snapshots launch — first attempt with --summary
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id-1'),
        // docker inspect state for snapshots container (polling)
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":1}',
        // docker logs for snapshots container — locked repository error
        'docker_snapshots_logs' => "Fatal: unable to create lock in backend: repository is already locked exclusively by PID 12345\n",
        // docker rm -f snapshots container
        'snapshots_cleanup' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            // restic snapshots (snapshotPaths) — first attempt
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker rm -f snapshots container
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['snapshots_cleanup'];
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    // Allow disconnect to be called any number of times (it's called by the caller, not ResticWrapper)
    $executor->shouldReceive('disconnect')->byDefault();

    $wrapper = new ResticWrapper($executor);

    try {
        $wrapper->snapshotPaths($server, 'abc123', []);
        $this->fail('Expected RuntimeException for locked repository');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('unable to create lock');
    }

    // Should only launch snapshots ONCE (no retry)
    $snapLaunchCount = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'snapshots') && str_contains($c, '--json'))->count();
    expect($snapLaunchCount)->toBe(1);
});

it('snapshotPaths: flag rejection error retries without --summary and succeeds', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];

    // First attempt: flag rejection error (unknown flag --summary)
    // Second attempt: succeeds without --summary
    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        // restic snapshots launch — first attempt with --summary (fails)
        'restic_snapshots_launch_1' => new CommandResult(0, 'snapshots-container-id-1'),
        // restic snapshots launch — second attempt without --summary (succeeds)
        'restic_snapshots_launch_2' => new CommandResult(0, 'snapshots-container-id-2'),
        // docker inspect state for snapshots container (polling) - first attempt
        'docker_inspect_state_running_1' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped_1' => '{"Running":false,"ExitCode":1}',
        // docker inspect state for snapshots container (polling) - second attempt
        'docker_inspect_state_running_2' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped_2' => '{"Running":false,"ExitCode":0}',
        // docker logs for snapshots container — first attempt: flag rejection error
        'docker_snapshots_logs_1' => "Fatal: unknown flag: --summary\n",
        // docker logs for snapshots container — second attempt: success
        'docker_snapshots_logs_2' => json_encode([['id' => 'abc123', 'paths' => ['/srv/data']]]),
        // docker rm -f snapshots container
        'snapshots_cleanup' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                static $launchCount = 0;
                $launchCount++;

                return $launchCount === 1 ? $config['restic_snapshots_launch_1'] : $config['restic_snapshots_launch_2'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll <= 2) {
                    // First attempt polls
                    return new CommandResult(0, $snapPoll === 1 ? $config['docker_inspect_state_running_1'] : $config['docker_inspect_state_stopped_1']);
                } else {
                    // Second attempt polls
                    return new CommandResult(0, $snapPoll === 3 ? $config['docker_inspect_state_running_2'] : $config['docker_inspect_state_stopped_2']);
                }
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                static $logCount = 0;
                $logCount++;

                return $logCount === 1 ? new CommandResult(0, $config['docker_snapshots_logs_1']) : new CommandResult(0, $config['docker_snapshots_logs_2']);
            }

            // docker rm -f snapshots container
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['snapshots_cleanup'];
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    // Allow disconnect to be called any number of times (it's called by the caller, not ResticWrapper)
    $executor->shouldReceive('disconnect')->byDefault();

    $wrapper = new ResticWrapper($executor);

    $paths = $wrapper->snapshotPaths($server, 'abc123', []);

    expect($paths)->toBe(['/srv/data']);

    // Should launch snapshots TWICE (first with --summary, retry without)
    $snapLaunchCount = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'snapshots') && str_contains($c, '--json'))->count();
    expect($snapLaunchCount)->toBe(2);

    // First launch should have --summary, second should not
    $snapCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'snapshots') && str_contains($c, '--json'))->values()->all();
    expect($snapCmds[0])->toContain('--summary');
    expect($snapCmds[1])->not->toContain('--summary');
});

it('snapshotPaths: bad snapshot id error throws on first attempt (no retry)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];

    // Bad snapshot id error — should NOT retry, throw immediately
    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        // restic snapshots launch — first attempt with --summary
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id-1'),
        // docker inspect state for snapshots container (polling)
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":1}',
        // docker logs for snapshots container — bad snapshot id error
        'docker_snapshots_logs' => "Fatal: snapshot abc123 not found\n",
        // docker rm -f snapshots container
        'snapshots_cleanup' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            // restic snapshots (snapshotPaths) — first attempt
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs']);
            }

            // docker rm -f snapshots container
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['snapshots_cleanup'];
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    // Allow disconnect to be called any number of times (it's called by the caller, not ResticWrapper)
    $executor->shouldReceive('disconnect')->byDefault();

    $wrapper = new ResticWrapper($executor);

    try {
        $wrapper->snapshotPaths($server, 'abc123', []);
        $this->fail('Expected RuntimeException for bad snapshot id');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('snapshot abc123 not found');
    }

    // Should only launch snapshots ONCE (no retry)
    $snapLaunchCount = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'snapshots') && str_contains($c, '--json'))->count();
    expect($snapLaunchCount)->toBe(1);
});

it('flag rejection on snapshots --summary retries without --summary and backup completes with stored_bytes = null', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];

    // First attempt: flag rejection error (unknown flag --summary)
    // Second attempt: succeeds without --summary (no summary block in output)
    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, ''),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        // restic snapshots launch — first attempt with --summary (fails with flag rejection)
        'restic_snapshots_launch_1' => new CommandResult(0, 'snapshots-container-id-1'),
        // restic snapshots launch — second attempt without --summary (succeeds)
        'restic_snapshots_launch_2' => new CommandResult(0, 'snapshots-container-id-2'),
        // docker inspect state for probe/init containers
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_probe_state_stopped' => '{"Running":false,"ExitCode":1}',
        'docker_inspect_init_state_stopped' => '{"Running":false,"ExitCode":0}',
        // docker inspect state for backup container
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        // docker inspect state for snapshots container — first attempt fails (exit 1), second succeeds (exit 0)
        'docker_inspect_snap_stopped_fail' => '{"Running":false,"ExitCode":1}',
        'docker_inspect_snap_stopped_ok' => '{"Running":false,"ExitCode":0}',
        // docker logs for backup container
        'docker_logs' => <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        // docker logs for snapshots container — first attempt: flag rejection error
        'docker_snapshots_logs_1' => "Fatal: unknown flag: --summary\n",
        // docker logs for snapshots container — second attempt: success WITHOUT summary block
        'docker_snapshots_logs_2' => json_encode([['id' => 'abc123', 'paths' => ['/srv/data/test-app']]]),
        // docker rm -f snapshots container
        'snapshots_cleanup' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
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

            // docker ps -q
            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }

            // docker inspect --format '{{json .}}' for container detection
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }

            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }

            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }

            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }

            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }

            // docker inspect state for probe/init containers (stratum-restic-init-)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, $config['docker_inspect_probe_state_stopped']);
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_init_state_stopped']);
            }

            // docker inspect state for backup container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-init-') && ! str_contains($command, 'stratum-restic-snap-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs for probe/init containers (stratum-restic-init-)
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, '');
            }

            // docker logs for backup container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-') && ! str_contains($command, 'stratum-restic-snap-') && ! str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, $config['docker_logs']);
            }

            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                static $launchCount = 0;
                $launchCount++;

                return $launchCount === 1 ? $config['restic_snapshots_launch_1'] : $config['restic_snapshots_launch_2'];
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll <= 2) {
                    // First attempt polls: running then stopped with exit code 1 (failure)
                    return new CommandResult(0, $snapPoll === 1 ? $config['docker_inspect_state_running'] : $config['docker_inspect_snap_stopped_fail']);
                } else {
                    // Second attempt polls: running then stopped with exit code 0 (success)
                    return new CommandResult(0, $snapPoll === 3 ? $config['docker_inspect_state_running'] : $config['docker_inspect_snap_stopped_ok']);
                }
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                static $logCount = 0;
                $logCount++;

                return $logCount === 1 ? new CommandResult(0, $config['docker_snapshots_logs_1']) : new CommandResult(0, $config['docker_snapshots_logs_2']);
            }

            // docker rm -f snapshots container
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['snapshots_cleanup'];
            }

            // docker inspect state for stats container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for stats container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, '{"total_size":525}');
            }

            // docker rm -f stats container
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return new CommandResult(0, '');
            }

            // docker rm -f restic container (backup, init)
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // docker run -d for dump containers
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }

            // docker inspect state for dump container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;
                if ($dumpPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for dump container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, '');
            }

            // test -f for dump file verification
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }

            // docker rm -f for dump containers
            if (str_starts_with($command, 'docker rm -f stratum-dump-')) {
                return new CommandResult(0, '');
            }

            // integrity check containers (stratum-integrity-) — pg_restore --list sidecar
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $integrityPoll = 0;
                $integrityPoll++;
                if ($integrityPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }

            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }
            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }
            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    // Backup completes successfully
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->toBe('abc123')
        ->and($backup->manifest['snapshot']['snapshot_id'])->toBe('abc123')
        ->and($backup->manifest['snapshot']['stored_bytes'])->toBeNull(); // No summary block on retry

    // Two snapshots launches: first with --summary, second without
    $snapCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'snapshots') && str_contains($c, '--json'))->values()->all();
    expect($snapCmds)->toHaveCount(2);
    expect($snapCmds[0])->toContain('--summary');
    expect($snapCmds[1])->not->toContain('--summary');
});

it('persists restic progress 42.00 with bytes and files and ends at FINALIZING', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'docker_logs' => <<<'JSON'
{"message_type":"status","percent_done":0.42,"total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    $fresh = Backup::find($backup->id);

    expect($fresh->progress_percent)->toBe(42.0)
        ->and($fresh->progress_bytes_done)->toBe(512)
        ->and($fresh->progress_total_bytes)->toBe(1024)
        ->and($fresh->progress_files_done)->toBe(5)
        ->and($fresh->progress_total_files)->toBe(10)
        ->and($fresh->phase)->toBe(BackupPhase::FINALIZING);
});

it('sets phase to DUMPING_DATABASES while dumpEngine runs dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_logs' => <<<'JSON'
{"message_type":"status","total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ], true);

    $seenPhase = null;
    $dumpEngine = Mockery::mock(DatabaseDumpEngine::class);
    $dumpEngine->shouldReceive('runDumps')->andReturnUsing(function ($srv, $backupId, $stagingDir, $databases) use (&$seenPhase) {
        $seenPhase = Backup::find($backupId)?->phase;

        return [['status' => 'ok', 'container' => 'postgres', 'file' => '/tmp/dump.sql.gz', 'database' => 'test', 'integrity_ok' => true]];
    });

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        $dumpEngine,
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $runner->run($server, $destination, $plan);

    expect($seenPhase)->toBe(BackupPhase::DUMPING_DATABASES);
});

it('sets phase to STAGING_COMPOSE while composeStagingEngine runs staging', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_logs' => <<<'JSON'
{"message_type":"status","total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ], true);

    $seenPhase = null;
    $composeStagingEngine = Mockery::mock(ComposeStagingEngine::class);
    $composeStagingEngine->shouldReceive('runStaging')->andReturnUsing(function ($srv, $backupId, $composeStagingDir) use (&$seenPhase) {
        $seenPhase = Backup::find($backupId)?->phase;

        return [];
    });

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        $composeStagingEngine,
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $runner->run($server, $destination, $plan);

    expect($seenPhase)->toBe(BackupPhase::STAGING_COMPOSE);
});

it('sets phase to BACKING_UP before restic backup/initIfNeeded runs', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [
        'docker_logs' => <<<'JSON'
{"message_type":"status","total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        'docker_snapshots_logs' => '[]',
        'docker_restic_stats_logs' => '{"total_size":525}',
    ], true);

    $seenPhase = null;
    $resticWrapper = Mockery::mock(ResticWrapper::class);
    $resticWrapper->shouldReceive('initIfNeeded')->andReturnUsing(function ($srv, $env, $backupId) use (&$seenPhase) {
        $seenPhase = Backup::find($backupId)?->phase;

        return null;
    });
    $resticWrapper->shouldReceive('backup')->andReturn(['snapshot_id' => 'abc123', 'files_new' => 5, 'bytes_added' => 1024, 'total_files' => 15, 'total_bytes' => 2048]);
    $resticWrapper->shouldReceive('snapshotPaths')->andReturn(['/mnt/data/test-app']);
    $resticWrapper->shouldReceive('snapshotFootprint')->andReturn(525);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        $resticWrapper,
        app(AuditLogger::class),
    );

    $runner->run($server, $destination, $plan);

    expect($seenPhase)->toBe(BackupPhase::BACKING_UP);
});

it('passes plan item excludes to restic backup command as --exclude', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan, , , $planItem] = createBackupTestFixtures();
    $planItem->update(['excludes' => [['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails']]]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $backupCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmds->count())->toBe(1);
    $backupCmd = $backupCmds->first();
    expect($backupCmd)->toContain("--exclude '/mnt/photos/thumbs'");
});

it('restic backup command has no --exclude when plan has no item excludes', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $backupCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmds->count())->toBe(1);
    $backupCmd = $backupCmds->first();
    expect($backupCmd)->not->toContain('--exclude');
});

it('restic backup command carries exactly one --exclude for a plan item excludes entry', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan, , , $planItem] = createBackupTestFixtures();
    $planItem->update(['excludes' => [['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails']]]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $backupCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmds->count())->toBe(1);
    $backupCmd = $backupCmds->first();
    expect($backupCmd)->toContain("--exclude '/mnt/photos/thumbs'");
    expect(substr_count($backupCmd, '--exclude'))->toBe(1);
});

it('shipped Immich rule reaches restic --exclude', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);

    $immich = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'immich-server',
        'name' => 'Immich',
        'metadata' => ['labels' => []],
    ]);

    $storageItem = StorageItem::factory()->forApplication($immich, 'immich_data', '/data')
        ->create([
            'server_id' => $server->id,
            'host_path' => '/mnt/photos',
            'size_bytes' => 10737418240,
        ]);

    app(ClassificationRunner::class)->run($server);

    $plan = app(BackupPlanBuilder::class)->build($server);

    app(PlanFinalization::class)->finalize($plan);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $storageItem->id)
        ->firstOrFail();

    expect($planItem->excludes)->toBe([['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, [], true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $backupCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'));
    expect($backupCmds->count())->toBe(1);
    $backupCmd = $backupCmds->first();
    expect($backupCmd)->toContain("--exclude '/mnt/photos/thumbs'");
});

it('excludes databases from archived applications from dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Active application's database container
    $activeContainerId = 'active123';
    // Archived application's database container
    $archivedContainerId = 'archived456';

    $config = [
        'docker_ps' => "{$activeContainerId}\n{$archivedContainerId}\n",
        'docker_inspect' => <<<JSON
{"Id":"{$activeContainerId}","Name":"/active-db","Config":{"Hostname":"active-db","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"activeproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"{$archivedContainerId}","Name":"/archived-db","Config":{"Hostname":"archived-db","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"archivedproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    // Create archived application with the same container_name as the archived db
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'archived-db',
        'compose_project' => 'archivedproject',
        'compose_working_dir' => '/home/user/archivedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'archived_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('active-db')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('db')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('activeproject');

    // Verify only one dump container was launched (for active-db, not archived-db)
    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    expect($dumpCmds[0])->toContain('active-db');
    expect($dumpCmds[0])->not->toContain('archived-db');
});

it('excludes databases from applications with backup exclusion from dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Included application's database container
    $includedContainerId = 'included123';
    // Excluded application's database container
    $excludedContainerId = 'excluded456';

    $config = [
        'docker_ps' => "{$includedContainerId}\n{$excludedContainerId}\n",
        'docker_inspect' => <<<JSON
{"Id":"{$includedContainerId}","Name":"/included-db","Config":{"Hostname":"included-db","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"includedproject","com.docker.compose.project.working_dir":"/home/user/includedproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"{$excludedContainerId}","Name":"/excluded-db","Config":{"Hostname":"excluded-db","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"excludedproject","com.docker.compose.project.working_dir":"/home/user/excludedproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    // Create applications for both containers
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'included-db',
        'compose_project' => 'includedproject',
        'compose_working_dir' => '/home/user/includedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => null,
    ]);

    $excludedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'excluded-db',
        'compose_project' => 'excludedproject',
        'compose_working_dir' => '/home/user/excludedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => null,
    ]);

    // Create a stack exclusion for the excluded app's project
    ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'excludedproject',
        'compose_working_dir' => '/home/user/excludedproject',
        'excluded_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('included-db')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('db')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('includedproject');

    // Verify only one dump container was launched (for included-db, not excluded-db)
    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    expect($dumpCmds[0])->toContain('included-db');
    expect($dumpCmds[0])->not->toContain('excluded-db');
});

it('excludes databases from standalone applications with backup_excluded_at from dumps', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Included standalone application's database container
    $includedContainerId = 'included123';
    // Excluded standalone application's database container
    $excludedContainerId = 'excluded456';

    $config = [
        'docker_ps' => "{$includedContainerId}\n{$excludedContainerId}\n",
        'docker_inspect' => <<<JSON
{"Id":"{$includedContainerId}","Name":"/included-db","Config":{"Hostname":"included-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"{$excludedContainerId}","Name":"/excluded-db","Config":{"Hostname":"excluded-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    // Create included standalone application
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'included-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => null,
    ]);

    // Create excluded standalone application (application-level exclusion via backup_excluded_at)
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'excluded-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('included-db')
        ->and($backup->manifest['db_dumps'][0]['service'])->toBe('')
        ->and($backup->manifest['db_dumps'][0]['compose_project'])->toBe('');

    // Verify only one dump container was launched (for included-db, not excluded-db)
    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(1);
    expect($dumpCmds[0])->toContain('included-db');
    expect($dumpCmds[0])->not->toContain('excluded-db');
});

it('preserves duplicate container names in archived filter and exclusion lookup', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $sharedContainerId = 'shared123';
    $dupContainerId = 'dup456';

    $config = [
        'docker_ps' => "{$sharedContainerId}\n{$dupContainerId}\n",
        'docker_inspect' => <<<JSON
{"Id":"{$sharedContainerId}","Name":"/shared-db","Config":{"Hostname":"shared-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"{$dupContainerId}","Name":"/dup-db","Config":{"Hostname":"dup-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'shared-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => null,
        'archived_at' => now(),
    ]);
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'shared-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => now(),
        'archived_at' => null,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'dup-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => now(),
        'archived_at' => null,
    ]);
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'dup-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => null,
        'archived_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(0);

    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(0);
});

it('excludes a duplicate container name when the excluded row is created after the active row', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $sharedContainerId = 'shared123';
    $dupContainerId = 'dup456';

    $config = [
        'docker_ps' => "{$sharedContainerId}\n{$dupContainerId}\n",
        'docker_inspect' => <<<JSON
{"Id":"{$sharedContainerId}","Name":"/shared-db","Config":{"Hostname":"shared-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"{$dupContainerId}","Name":"/dup-db","Config":{"Hostname":"dup-db","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'shared-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => null,
        'archived_at' => now(),
    ]);
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'shared-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => now(),
        'archived_at' => null,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'dup-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => null,
        'archived_at' => null,
    ]);
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'dup-db',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
        'backup_excluded_at' => now(),
        'archived_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toHaveCount(0);

    $dumpCmds = collect($executed)->filter(fn ($c) => str_starts_with($c, 'docker run -d --name stratum-dump-'))->values()->all();
    expect($dumpCmds)->toHaveCount(0);
});

it('image inspect resolves digest into manifest images and updates Application row', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    // Create an Application that will match the container
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myproject-app-1',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_service' => 'app',
        'image' => 'nginx:old',
        'image_digest' => null,
    ]);

    $imageId = 'sha256:'.str_repeat('a', 64);

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<JSON
{"Id":"a1b2c3d4e5f6","Name":"/myproject-app-1","Image":"{$imageId}","Config":{"Hostname":"myproject-app-1","Image":"nginx:alpine","Labels":{"com.docker.compose.service":"app","com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'image_inspect' => "{$imageId} [\"nginx@sha256:abcdef123456\"]\n",
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['images'])->toHaveCount(1)
        ->and($backup->manifest['images'][0]['container_name'])->toBe('myproject-app-1')
        ->and($backup->manifest['images'][0]['image'])->toBe('nginx:alpine')
        ->and($backup->manifest['images'][0]['image_digest'])->toBe('nginx@sha256:abcdef123456')
        ->and($backup->manifest['images'][0]['application_id'])->toBe($app->id)
        ->and($backup->manifest['images_capture'])->toBe(['status' => 'ok', 'reason' => null]);

    // Verify Application row was updated
    $app->refresh();
    expect($app->image)->toBe('nginx:alpine')
        ->and($app->image_digest)->toBe('nginx@sha256:abcdef123456');
});

it('manifest image entries carry image_id from the parsed containers', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myproject-app-1',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_service' => 'app',
        'image' => 'nginx:old',
        'image_digest' => null,
    ]);

    $imageId = 'sha256:'.str_repeat('b', 64);

    $config = [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<JSON
{"Id":"a1b2c3d4e5f6","Name":"/myproject-app-1","Image":"{$imageId}","Config":{"Hostname":"myproject-app-1","Image":"nginx:alpine","Labels":{"com.docker.compose.service":"app","com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'image_inspect' => "{$imageId} [\"nginx@sha256:abcdef123456\"]\n",
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['images'])->toHaveCount(1)
        ->and($backup->manifest['images'][0]['image_id'])->toBe($imageId);
});

it('inspect failure writes empty images array, failed capture status, and backup completes', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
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

            // docker ps -q - succeeds
            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, "a1b2c3d4e5f6\n");
            }

            // docker inspect --format '{{json .}}' - FAILS
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(1, 'Error: permission denied');
            }

            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return new CommandResult(0, 'probe-container-id');
            }

            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return new CommandResult(0, '');
            }

            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'container-id-123');
            }

            // restic stats launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return new CommandResult(0, 'stats-container-id');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snapshots-container-id');
            }

            // docker inspect state for probe/init containers
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, '{"Running":false,"ExitCode":1}');
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for snapshots container
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for stats container
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker inspect state for backup container
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                if (str_contains($command, 'stratum-restic-snap-')) {
                    return new CommandResult(0, WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']));
                }
                if (str_contains($command, 'stratum-restic-stats-')) {
                    return new CommandResult(0, '{"total_size":525}');
                }

                return new CommandResult(0, <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON
                );
            }

            // docker rm -f
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            // mkdir -p
            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // rm -rf / --entrypoint rm
            if (str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['images'])->toBe([])
        ->and($backup->manifest['images_capture']['status'])->toBe('failed')
        ->and($backup->manifest['images_capture']['reason'])->not->toBeNull()
        ->and($backup->manifest['images_capture']['reason'])->not->toBe('');
});

it('never captures Stratum-owned containers in manifest images or detects them as databases', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10, 'backup.stats_timeout_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $config = [
        'docker_ps' => "owned-db\nnormal-db\n",
        'docker_inspect' => <<<'JSON'
{"Id":"owned-db","Name":"/stratum-dump-1-postgres","Config":{"Hostname":"stratum-dump-1-postgres","Image":"postgres:16","Labels":{"com.stratum.managed":"verification"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
{"Id":"normal-db","Name":"/myproject-db-1","Config":{"Hostname":"myproject-db-1","Image":"postgres:16","Labels":{"com.docker.compose.service":"db","com.docker.compose.project":"myproject"},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=secret"]},"HostConfig":{"NetworkMode":"bridge"}}
JSON,
        'docker_snapshots_logs' => WireFixtures::resticSnapshotsLog('abc123', ['/mnt/data/test-app']),
        'docker_restic_stats_logs' => '{"total_size":525}',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $backup = makeBackupRunner($executor)->run($server, $destination, $plan);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['images'])->toHaveCount(1)
        ->and($backup->manifest['images'][0]['container_name'])->toBe('myproject-db-1')
        ->and($backup->manifest['db_dumps'])->toHaveCount(1)
        ->and($backup->manifest['db_dumps'][0]['container_name'])->toBe('myproject-db-1');
});

it('REQUIRED included item with null host_path becomes a recorded skip', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    [$server, $destination, $plan] = createBackupTestFixtures();

    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'orphan-app',
    ]);
    $orphanStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app2->id,
        'mount_path' => '/data/orphan',
        'host_path' => null,
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $orphanItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $orphanStorage->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024,
    ]);

    $config = [
        'docker_ps' => '',
        'docker_inspect' => '',
    ];

    $executed = [];
    [$executor] = cannedBackupExecutor($server, $executed, $config, true);

    $runner = makeBackupRunner($executor);

    $backup = $runner->run($server, $destination, $plan);

    $resticCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'backup --json'))->values()->all();
    expect($resticCmds)->toHaveCount(1);
    expect($resticCmds[0])->not->toContain('orphan')
        ->and($resticCmds[0])->toContain('/mnt/data/test-app');

    expect($backup->manifest['skipped_items'])->toHaveCount(1)
        ->and($backup->manifest['skipped_items'][0]['reason'])->toBe('no host path measured')
        ->and($backup->manifest['skipped_items'][0]['backup_plan_item_id'])->toBe($orphanItem->id);

    // The skip entry carries exactly these five fields — no alias keys (id,
    // plan_item_id, plan_item, item_id, path) and no 'status' field, so no
    // consumer name can match a hedged alias that drifts from the canonical
    // shape (audit P2-1 / run-2 feedback).
    expect($backup->manifest['skipped_items'][0])->toHaveKeys([
        'backup_plan_item_id',
        'storage_item_id',
        'mount_path',
        'host_path',
        'reason',
    ])->and(array_keys($backup->manifest['skipped_items'][0]))->toHaveCount(5);
});
