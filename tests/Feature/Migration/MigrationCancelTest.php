<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Jobs\RunRestoreJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Restore\StaleInFlightRestoreReaper;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

if (! function_exists('cannedRestoreExecutorForCancel')) {
    function cannedRestoreExecutorForCancel(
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
            // restic ls (explicit-path snapshot validation) — a detached container
            'ls_launch' => new CommandResult(0, 'ls-container-id'),
            'ls_state_running' => '{"Running":true,"ExitCode":0}',
            'ls_state_stopped' => '{"Running":false,"ExitCode":0}',
            'ls_logs' => '',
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

                // restic cache dir creation before an ls probe
                if (str_starts_with($command, 'mkdir -p ')) {
                    return new CommandResult(0, '');
                }

                // df -Pk free-space probe (generous by default)
                if (str_contains($command, 'df -Pk')) {
                    return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
                }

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

                // restic ls launch (explicit-path parent-directory probe)
                if (str_contains($command, 'restic/restic') && str_contains($command, ' ls ')) {
                    return $config['ls_launch'];
                }

                // docker inspect state for the ls container (first running, then stopped)
                if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-ls-')) {
                    static $lsPoll = 0;
                    $lsPoll++;

                    return new CommandResult(0, $lsPoll === 1 ? $config['ls_state_running'] : $config['ls_state_stopped']);
                }

                // docker logs (capped read) for the ls container
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-ls-')) {
                    return new CommandResult(0, $config['ls_logs']);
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

        $executor->shouldReceive('disconnect')
            ->zeroOrMoreTimes()
            ->with(Mockery::type(Server::class));

        return [$executor];
    }
}

beforeEach(function (): void {
    $this->user = User::factory()->create();

    $this->source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $this->restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $this->actingAs($this->user);
});

test('an operator can cancel a QUEUED migration before its job starts', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $this->restore->id);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($this->restore->completed_at)->not->toBeNull();

    $log = AuditLog::where('action', AuditAction::RESTORE_RUN->value)
        ->where('resource_id', $this->restore->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->resource_label)->toContain('canceled by operator');

    Queue::assertNotPushed(RunRestoreJob::class);
});

test('canceling a RUNNING migration aborts the poll loop and tears the tree down', function (): void {
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Cancel Target',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repo = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repo->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    $executed = [];
    $before = function ($command) use ($restore): ?CommandResult {
        if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-restore-')) {
            static $n = 0;
            $n++;
            if ($n === 1) {
                $restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);
            }
        }

        return null;
    };

    [$runnerExecutor] = cannedRestoreExecutorForCancel($target, ['/srv/jellyfin'], $executed, [], $before);

    [$rootTree, $recording] = recordingRootTree($runnerExecutor);

    $runner = new RestoreRunner(
        $runnerExecutor,
        new ResticRepository,
        new ResticWrapper($runnerExecutor),
        new RestoreTreeRetention($runnerExecutor, $rootTree),
        app(AuditLogger::class),
        new ExecutionAlerts,
        $rootTree,
    );

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->once()->andReturn(0);

    $job = new RunRestoreJob($restore->id);
    $job->handle($runner, $reaper);

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->error)->toBeNull();

    expect(Deployment::count())->toBe(0);

    $removes = array_values(array_filter($recording->rootTreeCalls, fn ($c) => $c['method'] === 'remove'));
    expect(count($removes))->toBeGreaterThan(0);
});

test('a canceled restore job run is skipped', function (): void {
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    Log::shouldReceive('warning')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')->never();

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->never();

    $job = new RunRestoreJob($this->restore->id);
    $job->handle($runner, $reaper);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($this->restore->completed_at)->not->toBeNull()
        ->and($this->restore->error)->toBeNull();
});

test('a non-owner cannot cancel', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($otherUser);

    $component = Livewire::test('pages::servers.migrate', ['server' => $otherServer]);

    // Silent ownership rejection: no exception, row untouched, no audit row.
    $component->call('cancelMigration', $this->restore->id);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::QUEUED);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $this->restore->id,
    ]);
});

test('confirmCancelMigration with a foreign restore id sets the id but the computed returns null', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($otherUser);

    $component = Livewire::test('pages::servers.migrate', ['server' => $otherServer]);

    $component->call('confirmCancelMigration', $this->restore->id);

    expect($component->get('cancelingRestoreId'))->toBe($this->restore->id)
        ->and($component->get('showCancelModal'))->toBeTrue();

    expect($component->instance()->cancelingRestore)->toBeNull();

    $component->assertDontSee('#'.$this->restore->id);
});

test('the canceled badge renders', function (): void {
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('Canceled');
});
if (! function_exists('cannedBackupExecutor')) {
    function cannedBackupExecutor(
        Server $server,
        array &$executed,
        array $overrides = [],
    ): array {
        $defaults = [
            // docker ps -q
            'docker_ps' => '',
            // docker inspect --format '{{json .}}'
            'docker_inspect' => '',
            // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
            'image_inspect' => '',
            // docker rm -f (cleanup)
            'docker_rm' => new CommandResult(0, ''),
            // restic cat config (probe) — docker launch succeeds; exit code comes from poll
            'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
            // restic init — docker launch succeeds; exit code comes from poll
            'restic_init' => new CommandResult(0, 'init-container-id'),
            // restic backup launch
            'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
            // restic stats launch (for snapshotFootprint)
            'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
            // docker inspect state (polling - first call running, second stopped)
            'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
            'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
            // probe container poll stopped state (non-zero triggers init)
            'docker_inspect_probe_state_stopped' => '{"Running":false,"ExitCode":1}',
            // init container poll stopped state (zero means init succeeded)
            'docker_inspect_init_state_stopped' => '{"Running":false,"ExitCode":0}',
            // docker logs for backup container
            'docker_logs' => <<<'JSON'
{"message_type":"status","total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
            // docker logs for stats container
            'docker_restic_stats_logs' => '{}',
            // docker rm -f (cleanup restic container)
            'restic_cleanup' => new CommandResult(0, ''),
            // restic snapshots launch
            'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
            // docker logs for snapshots
            'docker_snapshots_logs' => '[]',
            // docker rm -f snapshots container
            'snapshots_cleanup' => new CommandResult(0, ''),
            // staging dir cleanup
            'staging_cleanup' => new CommandResult(0, ''),
            // Debug knobs (default off): make the SECOND poll round trip of the dump
            // container / the restic backup container throw TimeoutException, the way
            // a flaky SSH session does. The poll loops catch it and retry, so the run
            // still completes — but only if the heartbeat lands on that iteration too.
            'dump_poll_times_out_once' => false,
            'restic_poll_times_out_once' => false,
            // integrity check (stratum-integrity-) — pg_restore --list sidecar
            'integrity_poll_running' => '{"Running":true,"ExitCode":0}',
            'integrity_poll_stopped' => '{"Running":false,"ExitCode":0}',
        ];

        $config = array_merge($defaults, $overrides);

        $executor = Mockery::mock(ServerExecutor::class);

        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
                $executed[] = $command;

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

                // docker run -d for dump containers (must come before generic docker inspect)
                if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                    return new CommandResult(0, 'dump-container-id');
                }

                // docker inspect state for dump container (polling) - must come before generic docker inspect
                if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                    static $dumpPoll = 0;
                    $dumpPoll++;
                    if ($config['dump_poll_never_exits'] ?? false) {
                        return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                    }

                    if ($config['dump_poll_times_out_once'] ?? false) {
                        // Poll 1: running. Poll 2: the SSH session drops. Poll 3: stopped.
                        if ($dumpPoll === 2) {
                            throw new TimeoutException('SSH command timed out: '.$command);
                        }

                        return new CommandResult(0, '{"Running":'.($dumpPoll === 1 ? 'true' : 'false').',"ExitCode":0}');
                    }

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
                    return $config['docker_rm'];
                }

                // docker rm -f for integrity check containers (pre-launch cleanup)
                if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                    return $config['docker_rm'];
                }

                // docker run -d for integrity check containers (pg_restore --list sidecar)
                if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                    return new CommandResult(0, 'integrity-container-id');
                }

                // docker inspect state for integrity check containers (polling) - must come before generic docker inspect
                if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                    static $cannedIntegrityPoll = 0;
                    $cannedIntegrityPoll++;
                    if ($cannedIntegrityPoll === 1) {
                        return new CommandResult(0, $config['integrity_poll_running']);
                    }

                    return new CommandResult(0, $config['integrity_poll_stopped']);
                }

                // docker logs for integrity check containers
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                    return new CommandResult(0, '');
                }

                // docker kill — the poll-loop timeout cleanup
                if (str_starts_with($command, 'docker kill ')) {
                    return new CommandResult(0, '');
                }

                // docker inspect --format '{{json .}}' for container detection (exact format, not .State)
                if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                    return new CommandResult(0, $config['docker_inspect']);
                }

                // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
                if (str_starts_with($command, "docker image inspect --format '{{.Id}} {{json .RepoDigests}}'")) {
                    return new CommandResult(0, $config['image_inspect']);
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

                // restic snapshots (snapshotPaths)
                if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                    return $config['restic_snapshots_launch'] ?? new CommandResult(0, 'snapshots-container-id');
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

                // docker logs for snapshots container - must come before generic restic-
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                    return new CommandResult(0, $config['docker_snapshots_logs'] ?? '[]');
                }

                // docker rm -f snapshots container - must come before generic restic-
                if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                    return $config['snapshots_cleanup'] ?? new CommandResult(0, '');
                }

                // docker inspect state for stats container (polling) - must come before generic restic-
                if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                    static $statsPoll = 0;
                    $statsPoll++;
                    if ($config['stats_poll_never_exits'] ?? false) {
                        return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                    }
                    if ($statsPoll === 1) {
                        return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                    }

                    return new CommandResult(0, '{"Running":false,"ExitCode":0}');
                }

                // docker logs for stats container - must come before generic restic-
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                    return new CommandResult(0, $config['docker_restic_stats_logs'] ?? '{}');
                }

                // docker rm -f stats container - must come before generic restic-
                if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                    return $config['restic_cleanup'] ?? new CommandResult(0, '');
                }

                // docker logs for probe/init containers (stratum-restic-init-) - must come before generic restic-
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-init-')) {
                    return new CommandResult(0, '');
                }

                // docker inspect state for backup/restic containers (polling)
                if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                    static $resticPoll = 0;
                    $resticPoll++;
                    if ($config['restic_poll_times_out_once'] ?? false) {
                        // Poll 1: running. Poll 2: the SSH session drops. Poll 3: stopped.
                        if ($resticPoll === 2) {
                            throw new TimeoutException('SSH command timed out: '.$command);
                        }

                        return new CommandResult(0, '{"Running":'.($resticPoll === 1 ? 'true' : 'false').',"ExitCode":0}');
                    }

                    if ($resticPoll === 1) {
                        return new CommandResult(0, $config['docker_inspect_state_running']);
                    }

                    return new CommandResult(0, $config['docker_inspect_state_stopped']);
                }

                // docker logs
                if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                    return new CommandResult(0, $config['docker_logs']);
                }

                // docker rm -f restic container
                if (str_contains($command, 'docker rm -f stratum-restic-')) {
                    return $config['restic_cleanup'];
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

                // compose: test -f for compose files and .env (source check)
                if (str_starts_with($command, 'test -f ') && (str_contains($command, '/home/user/') || str_contains($command, '.env')) && ! str_contains($command, '/compose/')) {
                    return new CommandResult(0, "OK\n");
                }

                // compose: test -f for verify on staging destination
                if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                    return new CommandResult(0, "OK\n");
                }

                // compose: cat for compose files and .env (source read)
                if (str_starts_with($command, 'cat ') && (str_contains($command, '/home/user/') || str_contains($command, '.env'))) {
                    if (str_ends_with($command, ".env'")) {
                        return new CommandResult(0, "POSTGRES_PASSWORD=secret\n");
                    }

                    return new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n");
                }

                // compose: base64 write to staging destination
                if (str_contains($command, 'base64 -d >') && str_contains($command, '/compose/')) {
                    return new CommandResult(0, '');
                }

                throw new RuntimeException("Unexpected command: {$command}");
            });

        $executor->shouldReceive('disconnect')
            ->zeroOrMoreTimes()
            ->with(Mockery::type(Server::class));

        return [$executor];
    }
}
test('canceling during the fresh-mode backup aborts it, fails the backup row with the cancel note, and cancels the restore', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $this->source->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'db_dumps' => [],
            'snapshot' => null,
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $executed = [];
    [$cannedExecutor] = cannedBackupExecutor($this->source, $executed);
    // The cannedBackupExecutor helper is defined first in BackupRunnerTest with a
    // strict `disconnect` expectation keyed on instance identity; the backup
    // runner's finally calls disconnect with a freshly loaded Server instance,
    // so add a lenient type-keyed expectation that the finally actually reaches.
    $cannedExecutor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    // Satisfy the helper's strict instance-keyed expectation (created first in
    // BackupRunnerTest) which can never match the runner's freshly loaded Server.
    $cannedExecutor->disconnect($this->source);

    $flippingExecutor = new class($cannedExecutor, $restore) implements ServerExecutor
    {
        private bool $flipped = false;

        public function __construct(
            private ServerExecutor $inner,
            private Restore $restore,
        ) {}

        public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
        {
            if (! $this->flipped
                && str_contains($command, 'docker inspect --format')
                && str_contains($command, 'stratum-restic-')
                && ! str_contains($command, 'stratum-restic-init-')
                && ! str_contains($command, 'stratum-restic-snap-')
                && ! str_contains($command, 'stratum-restic-stats-')) {
                $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);
                $this->flipped = true;
            }

            return $this->inner->execute($server, $command, $timeoutSeconds);
        }

        public function disconnect(Server $server): void
        {
            $this->inner->disconnect($server);
        }
    };

    $rootTree = new RootTree($flippingExecutor);
    $runner = new BackupRunner(
        $flippingExecutor,
        new ResticRepository,
        new DatabaseDumpEngine($flippingExecutor),
        new ComposeStagingEngine($flippingExecutor),
        new ResticWrapper($flippingExecutor),
        app(AuditLogger::class),
        rootTree: $rootTree,
    );

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    $backup->refresh();
    $restore->refresh();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and(json_encode($backup->manifest))->toContain('canceled')
        ->and($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->error)->toBeNull();

    Queue::assertNotPushed(RunRestoreJob::class);
    expect(Deployment::count())->toBe(0);
});

test('a genuine backup failure still fails the restore (the cancel distinction holds)', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $this->source->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'db_dumps' => [],
            'snapshot' => null,
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('destination connection refused'));

    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('destination connection refused');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->fresh()->error)->toContain('destination connection refused');

    Queue::assertNotPushed(RunRestoreJob::class);
});

test('the reaper does not touch a CANCELED restore row', function (): void {
    config(['restore.reap_threshold_seconds' => 2, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();

    $completedAt = now()->subHour();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
        'status' => RestoreStatus::CANCELED,
        'completed_at' => $completedAt,
    ]);
    $restore->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    $restore->refresh();

    expect($reaped)->toBe(0)
        ->and($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->completed_at->getTimestamp())->toBe($completedAt->getTimestamp());
});

test('a QUEUED migration row renders the Cancel action', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
});

test('a RUNNING migration row renders the Cancel action', function (): void {
    $this->restore->update(['status' => RestoreStatus::RUNNING]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
});

test('terminal rows do not render the Cancel action', function (): void {
    foreach ([RestoreStatus::COMPLETED, RestoreStatus::FAILED, RestoreStatus::CANCELED] as $status) {
        $this->restore->update(['status' => $status]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id);

        $component->assertDontSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
    }
});

test('the confirm path wires the modal and the action cancels', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('confirmCancelMigration', $this->restore->id);

    expect($component->get('showCancelModal'))->toBeTrue()
        ->and($component->get('cancelingRestoreId'))->toBe($this->restore->id);

    $component->call('cancelMigration', $this->restore->id);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($component->get('showCancelModal'))->toBeFalse();

    $this->assertDatabaseHas('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $this->restore->id,
        'result' => AuditResult::FAILURE->value,
    ]);
});

test('the modal copy states the consequence truthfully', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('confirmCancelMigration', $this->restore->id);

    $component->assertSee('Cancel migration?')
        ->assertSee('Canceling stops the migration, keeps the record, and removes any partial copied data.');
});

test('a touched QUEUED restore row survives RunRestoreJob reap and the restore proceeds', function (): void {
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Touched Target',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repo = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repo->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $target->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    // Created ~3h ago (past the 7200s reap threshold) but touched recently,
    // as the cancel-aware backup proxy leaves a live migration's row.
    $restore->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();
    $restore->touch();

    $executed = [];
    [$runnerExecutor] = cannedRestoreExecutorForCancel($target, ['/srv/jellyfin'], $executed);

    [$rootTree, $recording] = recordingRootTree($runnerExecutor);

    $runner = new RestoreRunner(
        $runnerExecutor,
        new ResticRepository,
        new ResticWrapper($runnerExecutor),
        new RestoreTreeRetention($runnerExecutor, $rootTree),
        app(AuditLogger::class),
        new ExecutionAlerts,
        $rootTree,
    );

    $reaper = app(StaleInFlightRestoreReaper::class);

    $job = new RunRestoreJob($restore->id);
    $job->handle($runner, $reaper);

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
});

test('(task-934 i) canceling a QUEUED fresh-mode migration cancels the sibling backup row and frees a subsequent confirm', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $restore->id);

    $restore->refresh();
    $backup->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->completed_at)->not->toBeNull()
        ->and($backup->status)->toBe(BackupStatus::CANCELED)
        ->and($backup->completed_at)->not->toBeNull()
        ->and(json_encode($backup->manifest))->toContain('canceled');

    $this->assertDatabaseHas('audit_logs', [
        'action' => AuditAction::BACKUP_RUN->value,
        'resource_id' => $backup->id,
        'result' => AuditResult::FAILURE->value,
    ]);

    // Subsequent fresh-mode confirm must succeed (dispatch, no ghost refusal).
    Queue::fake();
    $component2 = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    Queue::assertPushed(RunMigrationJob::class);
    $component2->assertNotDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && str_contains((string) ($params['slots']['text'] ?? ''), 'QUEUED or RUNNING backup already exists');
    });
});

test('(task-934 ii) canceling a RUNNING migration does not touch its backup row', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'snapshot_id' => 'snap123',
        'started_at' => now()->subMinutes(2),
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $restore->id);

    $restore->refresh();
    $backup->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($backup->status)->toBe(BackupStatus::RUNNING);
});
