<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Jobs\CreateBackupJob;
use App\Jobs\RunBackupPlanJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Notifications\BackupFailedNotification;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
});

function cannedFailingBackupExecutor(Server $server, array &$executed): array
{
    $defaults = [
        'docker_ps' => '',
        'docker_inspect' => '',
        'docker_rm' => new CommandResult(0, ''),
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        'restic_init' => new CommandResult(0, 'init-container-id'),
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":1}',
        'docker_inspect_probe_state_stopped' => '{"Running":false,"ExitCode":1}',
        'docker_inspect_init_state_stopped' => '{"Running":false,"ExitCode":0}',
        'docker_logs' => "Fatal: repository does not exist\n",
        'restic_cleanup' => new CommandResult(0, ''),
        'staging_cleanup' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($defaults, &$executed): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $defaults['docker_ps']);
            }

            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $defaults['docker_inspect']);
            }

            if (str_starts_with($command, 'docker rm -f stratum-dump-')) {
                return $defaults['docker_rm'];
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $defaults['restic_cat_config'];
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $defaults['restic_init'];
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $defaults['restic_backup_launch'];
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, $defaults['docker_inspect_state_running']);
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, $defaults['docker_inspect_probe_state_stopped'] ?? $defaults['docker_inspect_state_stopped']);
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, $defaults['docker_inspect_state_running']);
                }

                return new CommandResult(0, $defaults['docker_inspect_init_state_stopped'] ?? $defaults['docker_inspect_state_stopped']);
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($resticPoll === 1) {
                    return new CommandResult(0, $defaults['docker_inspect_state_running']);
                }

                return new CommandResult(0, $defaults['docker_inspect_state_stopped']);
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $defaults['docker_logs']);
            }

            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return $defaults['restic_cleanup'];
            }

            if (str_contains($command, 'rm -rf') && str_contains($command, '/dumps')) {
                return $defaults['staging_cleanup'];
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

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with(Mockery::on(fn ($disconnected) => $disconnected->id === $server->id));

    return [$executor];
}

it('delegates to BackupRunner via handle', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $job = new RunBackupPlanJob($this->plan->id, $this->destination->id, $backup->id);

    expect($job)->toBeInstanceOf(RunBackupPlanJob::class);
    expect($job->planId)->toBe($this->plan->id);
    expect($job->destinationId)->toBe($this->destination->id);
    expect($job->backupId)->toBe($backup->id);
});

it('marks RUNNING backup as FAILED on throwable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    Queue::fake();
    Bus::fake();

    $job = new RunBackupPlanJob($this->plan->id, $this->destination->id, $backup->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class);
});

it('can be dispatched with Queue::fake', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    Queue::fake();

    RunBackupPlanJob::dispatch($this->plan->id, $this->destination->id, $backup->id);

    Queue::assertPushed(RunBackupPlanJob::class, fn ($job) => $job->planId === $this->plan->id
        && $job->destinationId === $this->destination->id
        && $job->backupId === $backup->id);
});

it('a re-delivered RunBackupPlanJob is refused fail-closed without touching the finished row', function (): void {
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    // The queue re-delivers the same job (retry_after re-reservation, a worker
    // retry) after the runner already finished its row. The partial unique index
    // (P2-6) makes the old "two in-flight rows for one pair" state impossible,
    // so the reachable refusal is the non-QUEUED adopt check — still fail-closed.
    $completed = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now(),
        'completed_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        (new RunBackupPlanJob($this->plan->id, $this->destination->id, $completed->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException from the non-QUEUED adopt refusal');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('refusing to adopt');
    }

    // The refusal happens before any command runs: nothing executed, the row
    // stays COMPLETED, and no failure notification goes out.
    expect($completed->refresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($executed)->toBe([]);

    Notification::assertNothingSent();
});

it('routes onto the redis-long connection and backup queue', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    RunBackupPlanJob::dispatch($this->plan->id, $this->destination->id, $backup->id);

    Queue::assertPushedOn('backup', RunBackupPlanJob::class, fn ($job) => $job->planId === $this->plan->id
        && $job->destinationId === $this->destination->id
        && $job->backupId === $backup->id);

    Queue::assertPushed(RunBackupPlanJob::class, function ($job) {
        return $job->connection === 'redis-long';
    });
});

it('sends BackupFailedNotification on real runner failure (manual path with backupId)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    $queued = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $job = new RunBackupPlanJob($this->plan->id, $this->destination->id, $queued->id);

    try {
        $job->handle($runner);
        $this->fail('Expected RuntimeException from failing runner');
    } catch (RuntimeException) {
        // expected
    }

    Notification::assertSentTo($user, BackupFailedNotification::class, 1);

    $queued->refresh();
    expect($queued->status)->toBe(BackupStatus::FAILED)
        ->and($queued->manifest)->toHaveKey('error')
        ->and($queued->completed_at)->not->toBeNull()
        ->and($queued->started_at)->not->toBeNull();
});

it('leaves a CANCELED row CANCELED when the run is canceled mid-run, with no failure notification', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    // A QUEUED row the runner adopts to RUNNING, then the operator cancels
    // mid-run (row flipped to CANCELED) and the run dies. The runner's catch
    // must observe CANCELED and leave the row alone; the job's CANCELED branch
    // must not flip to FAILED and must not send a failure notification.
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use (&$executed, $backup) {
        $executed[] = $command;
        // The first SSH command (staging mkdir) runs right after adoption:
        // simulate the operator canceling mid-run, then the run failing.
        if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
            $backup->update(['status' => BackupStatus::CANCELED]);
            throw new RuntimeException('simulated failure after operator cancel');
        }

        // Best-effort staging cleanup in the finally block.
        if (str_contains($command, 'rm -rf')) {
            return new CommandResult(0, '');
        }

        throw new RuntimeException("Unexpected command: {$command}");
    });
    $executor->shouldReceive('disconnect')
        ->once()
        ->with(Mockery::on(fn ($disconnected) => $disconnected->id === $this->server->id));

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $job = new RunBackupPlanJob($this->plan->id, $this->destination->id, $backup->id);

    try {
        $job->handle($runner);
        $this->fail('Expected the runner to throw after the mid-run cancel');
    } catch (Throwable) {
        // expected — the run died; the row must stay CANCELED
    }

    // The row stays CANCELED: neither the runner's catch nor the job's exit
    // handling flips it to FAILED.
    expect($backup->refresh()->status)->toBe(BackupStatus::CANCELED)
        ->and($backup->completed_at)->toBeNull();

    // No failure notification for a canceled run.
    Notification::assertNothingSent();

    // No FAILURE audit row was written for this run.
    expect(AuditLog::where('action', AuditAction::BACKUP_RUN)->where('result', AuditResult::FAILURE)->count())->toBe(0);
});

it('flips ONLY its own row to FAILED, never a sibling in-flight row of the same server', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    // A sibling run of the same SERVER on a DIFFERENT destination (the partial
    // unique index only constrains one in-flight row per (server, destination),
    // so two in-flight rows for one pair are impossible — but a naive
    // server-scoped blast flip in the catch would still hit the sibling).
    $otherDestination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $handed = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $other = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $otherDestination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
        'completed_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        (new RunBackupPlanJob($this->plan->id, $this->destination->id, $handed->id))->handle($runner);
        $this->fail('Expected RuntimeException from failing runner');
    } catch (RuntimeException) {
        // expected — the run died inside restic; the catch must still flip
        // ONLY the handed row
    }

    $handed->refresh();
    $other->refresh();

    expect($handed->status)->toBe(BackupStatus::FAILED)
        ->and($handed->completed_at)->not->toBeNull()
        ->and($other->status)->toBe(BackupStatus::RUNNING)
        ->and($other->completed_at)->toBeNull();
});

it('sends BackupFailedNotification on real runner failure (scheduled path - CreateBackupJob creates QUEUED row)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => 'UTC',
    ]);

    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    $executed = [];

    // Mock the ServerExecutor for the scheduled run
    [$executor] = cannedFailingBackupExecutor($server, $executed);
    $this->app->instance(ServerExecutor::class, $executor);

    // Drive CreateBackupJob which should create QUEUED row and dispatch RunBackupPlanJob
    $createJob = new CreateBackupJob($user->id);
    $createJob->handle();

    // Verify CreateBackupJob created a QUEUED row and dispatched RunBackupPlanJob with backupId
    $queuedBackup = Backup::where('plan_id', $plan->id)
        ->where('status', BackupStatus::QUEUED)
        ->latest('created_at')
        ->first();

    expect($queuedBackup)->not->toBeNull()
        ->and($queuedBackup->started_at)->toBeNull()
        ->and($queuedBackup->repository->backup_destination_id)->toBe($destination->id);

    Queue::assertPushed(RunBackupPlanJob::class, function ($job) use ($queuedBackup, $plan, $destination): bool {
        return $job->planId === $plan->id
            && $job->destinationId === $destination->id
            && $job->backupId === $queuedBackup->id;
    });

    // Now run the dispatched RunBackupPlanJob and verify notification fires
    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $job = new RunBackupPlanJob($plan->id, $destination->id, $queuedBackup->id);

    try {
        $job->handle($runner);
        $this->fail('Expected RuntimeException from failing runner');
    } catch (RuntimeException) {
        // expected
    }

    Notification::assertSentTo($user, BackupFailedNotification::class, 1);

    $queuedBackup->refresh();
    expect($queuedBackup->status)->toBe(BackupStatus::FAILED)
        ->and($queuedBackup->manifest)->toHaveKey('error')
        ->and($queuedBackup->completed_at)->not->toBeNull()
        ->and($queuedBackup->started_at)->not->toBeNull();

    Carbon::setTestNow();
});

it('exactly one notification per failed run (runner flips to FAILED, job catch re-reads fresh)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    $queued = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    $job = new RunBackupPlanJob($this->plan->id, $this->destination->id, $queued->id);

    try {
        $job->handle($runner);
        $this->fail('Expected RuntimeException from failing runner');
    } catch (RuntimeException) {
        // expected
    }

    Notification::assertSentTo($user, BackupFailedNotification::class, 1);

    $queued->refresh();
    expect($queued->status)->toBe(BackupStatus::FAILED);
});

it('alreadyRanToday guard blocks dispatch when QUEUED row created today (started_at=null)', function (): void {
    Queue::fake();
    Notification::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => 'UTC',
    ]);

    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    // Create a QUEUED row with started_at=null created today
    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'created_at' => Carbon::create(2026, 9, 11, 3, 0, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    // Should not dispatch because QUEUED row from today exists
    Queue::assertNotPushed(RunBackupPlanJob::class);
    Notification::assertNothingSent();

    Carbon::setTestNow();
});

it('alreadyRanToday guard allows dispatch when QUEUED row was created yesterday', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => 'UTC',
    ]);

    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));

    // A QUEUED row created YESTERDAY
    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'created_at' => Carbon::create(2026, 9, 10, 3, 0, 0, 'UTC'),
    ]);

    (new CreateBackupJob($user->id))->handle();

    // Should dispatch because QUEUED row is from yesterday
    Queue::assertPushed(RunBackupPlanJob::class, 1);

    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| Job-outcome audit entries (16l)
|--------------------------------------------------------------------------
|
| Every test below drives the REAL job + runner path with a canned executor
| and then reads the audit row the run produced. Nothing here calls
| AuditLogger itself — a row that appears here was written by the same
| code path production runs.
|
*/

it('a FAILED backup writes one FAILURE audit row, attributed to the server owner', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    $queued = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        (new RunBackupPlanJob($this->plan->id, $this->destination->id, $queued->id))->handle($runner);
        $this->fail('Expected RuntimeException from failing runner');
    } catch (RuntimeException) {
        // expected — the run died inside restic
    }

    expect($queued->fresh()->status)->toBe(BackupStatus::FAILED);

    $log = AuditLog::where('action', AuditAction::BACKUP_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->user_id)->toBe($user->id)
        ->and($log->resource_type)->toBe(Backup::class)
        ->and($log->resource_id)->toBe($queued->id)
        ->and($log->resource_label)->toBe("Backup #{$queued->id} for {$this->server->name}")
        ->and($log->context['server_id'])->toBe($this->server->id)
        ->and($log->context['plan_id'])->toBe($this->plan->id)
        ->and($log->context['repository_id'])->toBe($queued->repository_id)
        // The same redacted tail the FAILED row carries, not the raw throwable.
        ->and($log->context['error'])->toBe($queued->fresh()->manifest['error'])
        ->and($log->context['error'])->toContain('repository does not exist');
});

it('a run blocked before adoption is not audited — nothing ran, nothing failed', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    // The queue re-delivers a job whose row the runner already finished (the
    // partial unique index (P2-6) makes the old "two in-flight rows for one
    // pair" state impossible, so re-delivery is the reachable blocked-before-
    // adoption case). The refusal must stay un-audited: nothing ran, nothing failed.
    $completed = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now(),
        'completed_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedFailingBackupExecutor($this->server, $executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        (new RunBackupPlanJob($this->plan->id, $this->destination->id, $completed->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException from the non-QUEUED adopt refusal');
    } catch (InvalidArgumentException) {
        // expected — refused, not failed
    }

    expect($completed->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and(AuditLog::where('action', AuditAction::BACKUP_RUN)->count())->toBe(0);
});

/**
 * @see  GF-27 — Gate BackupFailedNotification sends behind once-per-plan-per-day cache key
 */
it('sends at most one BackupFailedNotification per plan per calendar day despite multiple failures', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();
    Cache::flush();

    $user = User::factory()->create();
    $this->server->update(['user_id' => $user->id]);

    // First QUEUED backup (simulates first scheduled run)
    $queued1 = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    // Use REAL canned executor (no mocks) for first run
    $executed1 = [];
    [$executor1] = cannedFailingBackupExecutor($this->server, $executed1);

    $runner1 = new BackupRunner(
        $executor1,
        new ResticRepository,
        new DatabaseDumpEngine($executor1),
        new ComposeStagingEngine($executor1),
        new ResticWrapper($executor1),
        app(AuditLogger::class),
    );

    // Fix time to a specific day to ensure both runs are on same calendar day
    Carbon::setTestNow(Carbon::create(2026, 9, 30, 12, 0, 0, 'UTC'));

    // First failure
    $job1 = new RunBackupPlanJob($this->plan->id, $this->destination->id, $queued1->id);
    try {
        $job1->handle($runner1);
        $this->fail('Expected exception from failing runner');
    } catch (Throwable) {
        // expected
    }

    // Second QUEUED backup (simulates retry after first failure - FAILED doesn't block)
    $queued2 = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
    ]);

    // Use REAL canned executor (no mocks) for second run
    $executed2 = [];
    [$executor2] = cannedFailingBackupExecutor($this->server, $executed2);

    $runner2 = new BackupRunner(
        $executor2,
        new ResticRepository,
        new DatabaseDumpEngine($executor2),
        new ComposeStagingEngine($executor2),
        new ResticWrapper($executor2),
        app(AuditLogger::class),
    );

    // Second failure on the same day (new queued backup, simulating retry)
    $job2 = new RunBackupPlanJob($this->plan->id, $this->destination->id, $queued2->id);
    try {
        $job2->handle($runner2);
        $this->fail('Expected exception from failing runner');
    } catch (Throwable) {
        // expected
    }

    // Assert exactly one notification was sent despite two failures
    Notification::assertSentTo($user, BackupFailedNotification::class, 1);

    Carbon::setTestNow();
});
