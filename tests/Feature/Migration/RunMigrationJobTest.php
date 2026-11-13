<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Jobs\RunRestoreJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Carbon\Carbon;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->source = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
        'preferred_backup_destination_id' => null,
    ]);
    $this->target = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $this->repository = BackupRepository::factory()->create([
        'backup_destination_id' => $this->destination->id,
        'server_id' => $this->source->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $this->source->update(['preferred_backup_destination_id' => $this->destination->id]);

    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
});

/**
 * The two rows confirmMigration creates: a QUEUED Backup (fresh mode) and a
 * QUEUED Restore pointing at it, both owned by the run.
 *
 * @return array{0: Backup, 1: Restore}
 */
function runMigrationQueuedRows(
    Server $source,
    Server $target,
    BackupPlan $plan,
    BackupRepository $repository,
): array {
    $backup = Backup::factory()->create([
        'server_id' => $source->id,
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
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    return [$backup, $restore];
}

it('guard 1: fails when servers have different user_id and fails both owned rows', function (): void {
    Queue::fake();

    $otherUser = User::factory()->create();
    $otherTarget = Server::factory()->create([
        'user_id' => $otherUser->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    [$backup, $restore] = runMigrationQueuedRows($this->source, $otherTarget, $this->plan, $this->repository);

    $job = new RunMigrationJob($this->source->id, $otherTarget->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('do not share the same user');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 2: fails when target is the source and fails both owned rows', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->source, $this->plan, $this->repository);

    $job = new RunMigrationJob($this->source->id, $this->source->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('cannot be the same as source');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 3: fails when target is not CONNECTED and fails both owned rows', function (): void {
    Queue::fake();

    $this->target->update(['connection_status' => ServerConnectionStatus::DISCOVERING]);

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $job = new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not CONNECTED');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('fresh re-check: fails when the pre-created backup plan is not finalized', function (): void {
    Queue::fake();

    $this->plan->update(['finalized_at' => null]);

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $job = new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not finalized');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('fresh re-check: fails when the pre-created backup plan has a blocked_reason', function (): void {
    Queue::fake();

    $this->plan->update(['blocked_reason' => 'UNKNOWN paths present']);

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $job = new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not finalized')
            ->and($e->getMessage())->toContain('UNKNOWN paths present');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 6 race re-check: a foreign RUNNING backup fails both owned rows', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    // The partial unique index on (server_id, repository_id) where
    // status in ('queued','running') makes this state unreachable through
    // normal inserts — that is the point of the job-side race re-check. Drop
    // the index inside the RefreshDatabase transaction (rolled back at test
    // end) to simulate the window between confirm's guard and the re-check.
    DB::statement('drop index "ux_backups_server_repository_in_flight"');

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $job = new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A RUNNING backup already exists');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 7 race re-check: a foreign QUEUED restore on the target fails both owned rows', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    // As in the guard 6 race test, the partial unique index on the target
    // normally makes a second in-flight restore unreachable; drop it inside
    // the RefreshDatabase transaction to simulate the race window.
    DB::statement('drop index "ux_restores_target_server_in_flight"');

    $foreignBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-foreign',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $foreignBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $job = new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A QUEUED or RUNNING restore already exists executing on target server');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('happy path: fills the pre-created backup and dispatches the pre-created restore', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type(BackupDestination::class),
            Mockery::type(BackupPlan::class),
            Mockery::on(fn (Backup $b): bool => $b->id === $backup->id),
            Mockery::type('int')
        )
        ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
            $queued->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap-456',
                'completed_at' => now(),
            ]);

            return $queued->fresh();
        });

    Log::shouldReceive('error')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    expect(Backup::count())->toBe(1)
        ->and($backup->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->fresh()->snapshot_id)->toBe('snap-456');

    $adopted = Restore::first();
    expect($adopted)->not->toBeNull()
        ->and($adopted->id)->toBe($restore->id)
        ->and($adopted->server_id)->toBe($this->source->id)
        ->and($adopted->backup_id)->toBe($backup->id)
        ->and($adopted->target_server_id)->toBe($this->target->id)
        ->and($adopted->restore_databases)->toBeTrue()
        ->and($adopted->restore_persistent)->toBeTrue()
        ->and($adopted->status)->toBe(RestoreStatus::QUEUED)
        ->and($adopted->started_at)->toBeNull()
        ->and($adopted->completed_at)->toBeNull()
        ->and($adopted->error)->toBeNull();

    Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
        return $dispatchedJob->restoreId === $restore->id;
    });
});

it('failure while filling the backup: marks the pre-created backup AND restore FAILED with the error', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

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
        ->and($backup->fresh()->completed_at)->not->toBeNull()
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->fresh()->error)->toContain('destination connection refused')
        ->and($restore->fresh()->completed_at)->not->toBeNull();

    Queue::assertNotPushed(RunRestoreJob::class);
});

it('failure after the backup completes: marks the pre-created restore FAILED with the error tail', function (): void {
    Queue::fake();

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
            $queued->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap-456',
                'completed_at' => now(),
            ]);

            return $queued->fresh();
        });

    // Bind a throwing Bus Dispatcher so RunRestoreJob::dispatch throws inside
    // the try block after the backup has completed.
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')
        ->once()
        ->andThrow(new RuntimeException('queue broker down'));
    $this->app->instance(Dispatcher::class, $bus);

    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('queue broker down');
    }

    // FIX B: the backup was filled to COMPLETED by the runner before the
    // dispatch threw; a restore-side failure must leave it exactly as the
    // runner left it.
    expect($backup->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->fresh()->snapshot_id)->toBe('snap-456')
        ->and($backup->fresh()->completed_at)->not->toBeNull()
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->fresh()->completed_at)->not->toBeNull()
        ->and($restore->fresh()->error)->toContain('queue broker down');

    Queue::assertNotPushed(RunRestoreJob::class);
});

/**
 * Mock pin for the reap wiring (mirrors RunRestoreJobTest's
 * `$reaper->shouldReceive('reap')->once()`): the job must reap exactly once,
 * for the TARGET server, on the happy path. Mockery verifies this expectation
 * at teardown, so removing the call turns the test red.
 */
it('reaps exactly once for the target server before dispatching', function (): void {
    Queue::fake();

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->once()
        ->with(Mockery::on(fn (Server $s): bool => $s->id === $this->target->id))
        ->andReturn(0);
    $this->app->instance(StaleInFlightRestoreReaper::class, $reaper);

    [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
            $queued->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap-789',
                'completed_at' => now(),
            ]);

            return $queued->fresh();
        });

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    expect($restore->fresh()->status)->toBe(RestoreStatus::QUEUED);
    Queue::assertPushed(RunRestoreJob::class);
});

it('backup mode: migrates from an existing completed backup without contacting the source', function (): void {
    Queue::fake();

    // Source has no finalized plan and no preferred destination — backup mode
    // never consults either.
    $this->plan->delete();
    $this->source->update(['preferred_backup_destination_id' => null]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-happy',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    expect(Backup::count())->toBe(1);

    $adopted = Restore::first();
    expect($adopted)->not->toBeNull()
        ->and($adopted->id)->toBe($restore->id)
        ->and($adopted->server_id)->toBe($this->source->id)
        ->and($adopted->backup_id)->toBe($backup->id)
        ->and($adopted->target_server_id)->toBe($this->target->id)
        ->and($adopted->restore_databases)->toBeTrue()
        ->and($adopted->restore_persistent)->toBeTrue()
        ->and($adopted->status)->toBe(RestoreStatus::QUEUED);

    Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
        return $dispatchedJob->restoreId === $restore->id;
    });
});

it('backup mode: source may be down — a FAILED source is never contacted', function (): void {
    Queue::fake();

    $this->source->update([
        'connection_status' => ServerConnectionStatus::FAILED,
        'preferred_backup_destination_id' => null,
    ]);
    $this->plan->delete();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-disconnected',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    expect($restore->fresh()->status)->toBe(RestoreStatus::QUEUED);
    Queue::assertPushed(RunRestoreJob::class);
});

it('backup mode: a post-adopt failure leaves the COMPLETED backup unchanged and fails the restore', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-stays',
        'completed_at' => now()->subHour(),
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // Post-adopt failure: the target went offline between confirm and dispatch.
    $this->target->update(['connection_status' => ServerConnectionStatus::DISCOVERING]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not CONNECTED');
    }

    // FIX B: the user's pre-existing COMPLETED selection must not be corrupted.
    expect($backup->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->fresh()->snapshot_id)->toBe('snap-stays')
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED);

    Queue::assertNotPushed(RunRestoreJob::class);
});

describe('deployAfterRestore parameter', function (): void {
    it('with deployAfterRestore false adopts the pre-created restore with deploy_after_restore false', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-deploy-false',
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::QUEUED,
            'deploy_after_restore' => false,
            'started_at' => null,
            'completed_at' => null,
        ]);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')->never();

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id, false))->handle($runner);

        expect($restore->fresh()->deploy_after_restore)->toBeFalse();
        Queue::assertPushed(RunRestoreJob::class);
    });

    it('with default deployAfterRestore true adopts the pre-created restore with deploy_after_restore true', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-deploy-true',
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::QUEUED,
            'deploy_after_restore' => true,
            'started_at' => null,
            'completed_at' => null,
        ]);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')->never();

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

        expect($restore->fresh()->deploy_after_restore)->toBeTrue();
        Queue::assertPushed(RunRestoreJob::class);
    });

    it('fresh mode with deployAfterRestore false adopts the pre-created restore with deploy_after_restore false', function (): void {
        Queue::fake();

        [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);
        $restore->update(['deploy_after_restore' => false]);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')
            ->once()
            ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
                $queued->update([
                    'status' => BackupStatus::COMPLETED,
                    'snapshot_id' => 'snap-fresh-deploy-false',
                    'completed_at' => now(),
                ]);

                return $queued->fresh();
            });

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id, false))->handle($runner);

        expect($restore->fresh()->deploy_after_restore)->toBeFalse();
        Queue::assertPushed(RunRestoreJob::class);
    });

    it('fresh mode with default deployAfterRestore true adopts the pre-created restore with deploy_after_restore true', function (): void {
        Queue::fake();

        [$backup, $restore] = runMigrationQueuedRows($this->source, $this->target, $this->plan, $this->repository);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')
            ->once()
            ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
                $queued->update([
                    'status' => BackupStatus::COMPLETED,
                    'snapshot_id' => 'snap-fresh-deploy-true',
                    'completed_at' => now(),
                ]);

                return $queued->fresh();
            });

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

        expect($restore->fresh()->deploy_after_restore)->toBeTrue();
        Queue::assertPushed(RunRestoreJob::class);
    });
});

it('the migration restores from the chosen backup\'s repository', function (): void {
    Queue::fake();

    $this->repository->update(['path' => 'repo-path-a', 'repository_password' => 'repo-pass-a']);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-repo',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    $adopted = Restore::first();
    expect($adopted)->not->toBeNull()
        ->and($adopted->backup_id)->toBe($backup->id);

    // Repository identity is read from the backup row; transport coverage
    // lives in RestoreRunnerTest.
    $repository = BackupRepository::findOrFail($backup->repository_id);
    expect($repository->path)->toBe('repo-path-a')
        ->and($repository->repository_password)->toBe('repo-pass-a');
});
