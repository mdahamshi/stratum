<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\RestoreStatus;
use App\Models\Alert;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use Illuminate\Support\Facades\Log;

/**
 * Self-contained canned ServerExecutor for restore runs (same dispatch shape as
 * the harness in tests/Feature/RestoreRunnerTest.php, kept local so this file
 * runs green on its own, not only when that file happens to be loaded).
 *
 * @param  list<string>  $snapshotPaths
 * @param  array<string, string>  $overrides
 */
function cannedExecutionAlertExecutor(array $snapshotPaths, array &$executed, array $overrides = []): ServerExecutor
{
    $config = array_merge([
        'restore_state_stopped' => '{"Running":false,"ExitCode":0}',
        'restore_logs' => 'restore finished',
    ], $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($snapshotPaths, &$executed, $config): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'rm -rf ')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, "snapshots 'abc123' --json")) {
                return new CommandResult(0, 'snapshots-container-id');
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;

                return new CommandResult(0, $snapPoll === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, json_encode([['id' => 'abc123', 'paths' => array_values($snapshotPaths)]]));
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore abc123')) {
                return new CommandResult(0, 'restore-container-id');
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-restore-')) {
                static $restorePoll = 0;
                $restorePoll++;

                return new CommandResult(0, $restorePoll === 1 ? '{"Running":true,"ExitCode":0}' : $config['restore_state_stopped']);
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, $config['restore_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * @param  list<string>  $snapshotPaths
 * @param  array<string, string>  $overrides
 * @return array{0: RestoreRunner, 1: ServerExecutor}
 */
function makeExecutionAlertRestoreRunner(array $snapshotPaths, array &$executed, array $overrides = []): array
{
    $executor = cannedExecutionAlertExecutor($snapshotPaths, $executed, $overrides);

    $runner = new RestoreRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreTreeRetention($executor),
        app(AuditLogger::class),
    );

    return [$runner, $executor];
}

it('a completed restore writes exactly one RESTORE_COMPLETED alert with duration context', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $restore->update(['started_at' => now()->subSeconds(5)]);

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeExecutionAlertRestoreRunner($snapshotPaths, $executed);

    $runner->run($restore);

    $alerts = Alert::where('alert_type', AlertType::RESTORE_COMPLETED)->get();
    expect($alerts)->toHaveCount(1);

    $alert = $alerts->first();
    expect($alert->alert_type)->toBe(AlertType::RESTORE_COMPLETED)
        ->and($alert->server_id)->toBe($server->id)
        ->and($alert->message)->toContain('#'.$restore->id)
        ->and($alert->context['run_id'])->toBe($restore->id)
        ->and($alert->context['run_class'])->toBe(Restore::class)
        ->and($alert->context['duration_seconds'])->toBeGreaterThanOrEqual(5)
        ->and($alert->context['target_path'])->toBe($restore->refresh()->target_path);
});

it('a failed restore writes one RESTORE_FAILED alert with scrubbed error, no raw stderr', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $canary = 'canary-secret-pw';

    $executed = [];
    [$runner, $executor] = makeExecutionAlertRestoreRunner(
        ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"],
        $executed,
        [
            'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
            'restore_logs' => "Fatal: unable to open repo\npermission denied\n-e RESTIC_PASSWORD='{$canary}' restic/restic restore\n",
        ],
    );

    try {
        $runner->run($restore);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException) {
        // expected
    }

    $alerts = Alert::where('alert_type', AlertType::RESTORE_FAILED)->get();
    expect($alerts)->toHaveCount(1);

    $alert = $alerts->first();
    expect($alert->alert_type)->toBe(AlertType::RESTORE_FAILED)
        ->and($alert->server_id)->toBe($server->id)
        ->and($alert->message)->toContain('#'.$restore->id)
        ->and($alert->context['run_id'])->toBe($restore->id)
        ->and($alert->context['run_class'])->toBe(Restore::class)
        ->and($alert->context['error'])->toContain('permission denied')
        ->and($alert->context['error'])->toContain('-e RESTIC_PASSWORD=***')
        ->and($alert->context['error'])->not->toContain($canary);
});

it('terminalizing the same run twice writes still exactly one row (dedup key)', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    [$runner, $executor] = makeExecutionAlertRestoreRunner($snapshotPaths, $executed);

    $runner->run($restore);

    // A refresh/reap re-runs the terminalization on the same row.
    $restore->update(['status' => RestoreStatus::QUEUED]);
    $runner->run($restore->refresh());

    expect(Alert::where('alert_type', AlertType::RESTORE_COMPLETED)->count())->toBe(1);
});

it('a throwing Alert creation is logged and does not fail the runner', function (): void {
    config(['restore.base_dir' => '/var/tmp/test-restores']);
    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $snapshotPaths = ['/srv/jellyfin', "/var/tmp/stratum/{$server->id}/{$backup->id}/dumps"];
    $executed = [];
    $executor = cannedExecutionAlertExecutor($snapshotPaths, $executed);

    // Make alert persistence itself throw, at the store boundary.
    $failingAlerts = new class extends ExecutionAlerts
    {
        protected function persist(array $attributes): Alert
        {
            throw new RuntimeException('alert storage unavailable');
        }
    };

    Log::spy();

    $runner = new RestoreRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreTreeRetention($executor),
        app(AuditLogger::class),
        $failingAlerts,
    );

    $runner->run($restore);

    expect($restore->refresh()->status)->toBe(RestoreStatus::COMPLETED);

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'Failed to create execution alert')
                && $context['alert_type'] === AlertType::RESTORE_COMPLETED->value
                && $context['run_class'] === Restore::class;
        })
        ->once();
});

it('the alerts index page shows the RESTORE_FAILED label for a seeded row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::RESTORE_FAILED,
        'message' => 'Restore failed #123',
        'context' => ['run_id' => 123, 'run_class' => Restore::class],
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Restore Failed')
        ->assertSee('Restore failed #123');
});
