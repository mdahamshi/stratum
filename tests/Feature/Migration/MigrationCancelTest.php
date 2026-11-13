<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunRestoreJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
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

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $this->actingAs($otherUser);

    try {
        $component->call('cancelMigration', $this->restore->id);
    } catch (Throwable $e) {
        // authorization (or transport) failure is acceptable
    }

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::QUEUED);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $this->restore->id,
    ]);
});

test('the canceled badge renders', function (): void {
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('Canceled');
});
