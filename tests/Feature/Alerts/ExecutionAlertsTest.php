<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationJob;
use App\Models\Alert;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use App\Services\Verification\IntegrityRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationRunLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Tests\Support\ResticCheckFixtures;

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

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, "snapshots --summary 'abc123' --json")) {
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

            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore --json abc123')) {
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

            // Pre-flight disk-space gate: report ample free space so the alert
            // tests exercise alert behavior, not the gate's refusal path.
            if (str_starts_with($command, 'df -Pk ')) {
                return new CommandResult(0, "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 999999999 1 999999998 1% /");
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

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreTreeRetention($executor, $fakeRootTree),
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

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreTreeRetention($executor, $fakeRootTree),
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

/**
 * Canned ServerExecutor for a backup run that dies at the restic backup step
 * (same dispatch shape as tests/Feature/BackupRunnerTest.php's
 * cannedBackupExecutor, kept local so this file runs green on its own). The
 * init probe answers "repo exists" (exit 0, init skipped) and the backup
 * container exits 1 with a restic error tail.
 */
function cannedExecutionAlertBackupExecutor(Server $server, array &$executed): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, 'probe-container-id');
            }

            if (str_contains($command, 'docker run -d') && str_contains($command, 'backup --json')) {
                return new CommandResult(0, 'backup-container-id');
            }

            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;

                return new CommandResult(0, $resticPoll === 1
                    ? '{"Running":true,"ExitCode":0}'
                    : '{"Running":false,"ExitCode":1}');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, "Fatal: repository does not exist\n");
            }

            if (str_starts_with($command, 'rm -rf')) {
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
            if (str_contains($command, 'rm -rf') && str_contains($command, '/compose')) {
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

    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Canned ServerExecutor for the restic-check container lifecycle (same dispatch
 * shape as tests/Feature/Verification/IntegrityRunnerTest.php's
 * cannedIntegrityExecutor, kept local so this file runs green on its own).
 *
 * @param  array{check_exit_code?: int, check_logs?: string}  $overrides
 */
function cannedExecutionAlertIntegrityExecutor(Server $server, array &$executed, array $overrides = []): ServerExecutor
{
    $exitCode = $overrides['check_exit_code'] ?? 0;
    $logs = $overrides['check_logs'] ?? ResticCheckFixtures::CLEAN;

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $exitCode, $logs): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker image inspect')) {
                return new CommandResult(0, '[]');
            }

            if (str_contains($command, 'docker pull')) {
                return new CommandResult(0, 'pulled');
            }

            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'mkdir -p')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, 'check-container-id');
            }

            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":'.$exitCode.'}');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-check-')) {
                return new CommandResult(0, $logs);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Build a fully wired IntegrityRunner over the canned executor (real wrapper,
 * real calculator) — the local twin of IntegrityRunnerTest's makeIntegrityRunner.
 *
 * @param  array{check_exit_code?: int, check_logs?: string}  $overrides
 */
function makeExecutionAlertIntegrityRunner(Server $server, array &$executed, array $overrides = []): IntegrityRunner
{
    $executor = cannedExecutionAlertIntegrityExecutor($server, $executed, $overrides);

    return new IntegrityRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        makeCalculator(),
        app(AuditLogger::class),
    );
}

it('a FAILED backup run writes exactly one BACKUP_FAILED alert with the scrubbed error context', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'backup.max_run_seconds' => 10,
    ]);

    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    $executor = cannedExecutionAlertBackupExecutor($server, $executed);
    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    expect(fn () => $runner->run($server, $destination, $plan))
        ->toThrow(RuntimeException::class);

    $backup = Backup::sole();
    expect($backup->status)->toBe(BackupStatus::FAILED);

    $alerts = Alert::where('alert_type', AlertType::BACKUP_FAILED)->get();
    expect($alerts)->toHaveCount(1);

    $alert = $alerts->first();
    expect($alert->server_id)->toBe($server->id)
        ->and($alert->message)->toContain('#'.$backup->id)
        ->and($alert->context['run_id'])->toBe($backup->id)
        ->and($alert->context['run_class'])->toBe(Backup::class)
        ->and($alert->context['plan_id'])->toBe($plan->id)
        ->and($alert->context['repository_id'])->toBe($backup->repository_id)
        ->and($alert->context['error'])->toContain('exit code 1')
        ->and($alert->context['error'])->toContain('Fatal: repository does not exist');
});

it('a DAMAGED integrity check writes one VERIFICATION_FAILED alert with the damaged-pack count', function (): void {
    config([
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

    $executed = [];
    makeExecutionAlertIntegrityRunner($server, $executed, [
        'check_logs' => ResticCheckFixtures::DAMAGED,
        'check_exit_code' => 1,
    ])->run($run);

    expect($run->refresh()->status)->toBe(VerificationRunStatus::FAILED);

    $alerts = Alert::where('alert_type', AlertType::VERIFICATION_FAILED)->get();
    expect($alerts)->toHaveCount(1);

    $alert = $alerts->first();
    expect($alert->server_id)->toBe($server->id)
        ->and($alert->message)->toContain('#'.$run->id)
        ->and($alert->context['run_id'])->toBe($run->id)
        ->and($alert->context['run_class'])->toBe(VerificationRun::class)
        ->and($alert->context['packs_missing_count'])->toBe(count($run->results['packs_missing']))
        ->and($alert->context['packs_missing_count'])->toBeGreaterThan(0)
        ->and($alert->context['errors'])->toBe($run->results['errors']);
});

it('a failing restore_test verification through the job writes one VERIFICATION_FAILED alert', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
    ]);

    [$server, , , , $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);

    (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        app(RecoveryScoreCalculator::class),
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    );

    expect($run->refresh()->status)->toBe(VerificationRunStatus::FAILED);

    $alerts = Alert::where('alert_type', AlertType::VERIFICATION_FAILED)->get();
    expect($alerts)->toHaveCount(1);

    $alert = $alerts->first();
    expect($alert->server_id)->toBe($server->id)
        ->and($alert->message)->toContain('#'.$run->id)
        ->and($alert->context['run_id'])->toBe($run->id)
        ->and($alert->context['run_class'])->toBe(VerificationRun::class)
        ->and($alert->context['health_check'])->toBe('unhealthy');
});

it('a runner write and a lifecycle write for the same run still land exactly one alert row (dedup key)', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, , , , $run] = createRestoreTestFixtures();

    $spy = new class extends ExecutionAlerts
    {
        /** @var list<array{type: AlertType, run_class: class-string, run_id: int}> */
        public array $calls = [];

        public function failure(AlertType $type, Model $run, string $message, array $context = []): ?Alert
        {
            $this->calls[] = ['type' => $type, 'run_class' => $run::class, 'run_id' => $run->getKey()];

            return parent::failure($type, $run, $message, $context);
        }
    };

    // The container-built lifecycle must see the same spy: it is the second
    // writer for this run (RunVerificationJob catch → handleFailure).
    app()->instance(ExecutionAlerts::class, $spy);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'health_inspects' => [
            ['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}'],
        ],
    ]);

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $fakeRootTree),
        new RestoreTreeRetention($executor, $fakeRootTree),
        app(AuditLogger::class),
        makeCalculator(),
        new RestoreTestSubjectSelector,
        null,
        $spy,
        rootTree: $fakeRootTree,
    );

    $throwingCalculator = Mockery::mock(RecoveryScoreCalculator::class);
    $throwingCalculator->shouldReceive('calculate')
        ->once()
        ->andThrow(new RuntimeException('score calculation exploded'));

    // The runner writes FAILED first (fail() helper — insufficient scratch
    // space), then the job's score calculation throws and the lifecycle
    // terminalizes the same row again: two writers, one dedup key, one row.
    expect(fn () => (new RunVerificationJob($run->id))->handle(
        $runner,
        Mockery::mock(IntegrityRunner::class),
        $throwingCalculator,
        app(StaleInFlightVerificationReaper::class),
        app(AuditLogger::class),
        app(VerificationRunLifecycle::class),
    ))->toThrow(RuntimeException::class, 'score calculation exploded');

    expect($run->refresh()->status)->toBe(VerificationRunStatus::FAILED);

    // Both writers attempted an alert…
    $verificationFailures = array_values(array_filter(
        $spy->calls,
        fn (array $call): bool => $call['type'] === AlertType::VERIFICATION_FAILED,
    ));
    expect($verificationFailures)->toHaveCount(2);

    // …and the dedup key collapsed them into a single row.
    expect(Alert::where('alert_type', AlertType::VERIFICATION_FAILED)->count())->toBe(1);
});
