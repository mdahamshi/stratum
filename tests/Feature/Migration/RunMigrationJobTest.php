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
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('implements ShouldQueue and carries the server ids', function (): void {
    $job = new RunMigrationJob($this->source->id, $this->target->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->sourceServerId)->toBe($this->source->id)
        ->and($job->targetServerId)->toBe($this->target->id);
});

it('routes onto the redis-long connection and backup queue', function (): void {
    Queue::fake();

    RunMigrationJob::dispatch($this->source->id, $this->target->id);

    Queue::assertPushedOn('backup', RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id;
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->connection === 'redis-long';
    });
});

it('guard 1: fails when servers have different user_id', function (): void {
    Queue::fake();

    $otherUser = User::factory()->create();
    $otherTarget = Server::factory()->create([
        'user_id' => $otherUser->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $job = new RunMigrationJob($this->source->id, $otherTarget->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('do not share the same user');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 2: fails when target is the source', function (): void {
    Queue::fake();

    $job = new RunMigrationJob($this->source->id, $this->source->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('cannot be the same as source');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 3: fails when target is not CONNECTED', function (): void {
    Queue::fake();

    $this->target->update(['connection_status' => ServerConnectionStatus::DISCOVERING]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('is not CONNECTED');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 4: fails when source has no finalized plan', function (): void {
    Queue::fake();

    $this->plan->update(['finalized_at' => null]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('has no finalized backup plan');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 4: fails when source plan has blocked_reason', function (): void {
    Queue::fake();

    $this->plan->update(['blocked_reason' => 'UNKNOWN paths present']);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('has no finalized backup plan');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 5: fails when source has no preferred backup destination', function (): void {
    Queue::fake();

    $this->source->update(['preferred_backup_destination_id' => null]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('has no preferred backup destination');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 6: fails when RUNNING backup exists for source/destination', function (): void {
    Queue::fake();

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A RUNNING backup already exists');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 7: fails when QUEUED restore exists executing on target', function (): void {
    Queue::fake();

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A QUEUED or RUNNING restore already exists executing on target');
    }

    expect(Restore::count())->toBe(1);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('guard 7: fails when RUNNING restore exists executing on target', function (): void {
    Queue::fake();

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        $job->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A QUEUED or RUNNING restore already exists executing on target');
    }

    expect(Restore::count())->toBe(1);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('happy path: creates Restore row with all fields and dispatches RunRestoreJob', function (): void {
    Queue::fake();

    $runner = Mockery::mock(BackupRunner::class);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap456',
    ]);

    $runner->shouldReceive('run')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type(BackupDestination::class),
            Mockery::type(BackupPlan::class)
        )
        ->andReturn($backup);

    Log::shouldReceive('error')->never();

    $job = new RunMigrationJob($this->source->id, $this->target->id);
    $job->handle($runner);

    $restore = Restore::first();
    expect($restore)->not->toBeNull()
        ->and($restore->server_id)->toBe($this->source->id)
        ->and($restore->backup_id)->toBe($backup->id)
        ->and($restore->target_server_id)->toBe($this->target->id)
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue()
        ->and($restore->status)->toBe(RestoreStatus::QUEUED)
        ->and($restore->started_at)->toBeNull()
        ->and($restore->completed_at)->toBeNull()
        ->and($restore->error)->toBeNull();

    Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
        return $dispatchedJob->restoreId === $restore->id;
    });
});

it('failure after Restore row creation: marks Restore FAILED with error tail', function (): void {
    Queue::fake();

    $runner = Mockery::mock(BackupRunner::class);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap456',
    ]);

    // Runner succeeds, returns backup
    $runner->shouldReceive('run')
        ->once()
        ->andReturn($backup);

    // Bind a throwing Bus Dispatcher so RunRestoreJob::dispatch throws
    // inside the try block after Restore::create
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')
        ->once()
        ->andThrow(new RuntimeException('queue broker down'));
    $this->app->instance(Dispatcher::class, $bus);

    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    $job = new RunMigrationJob($this->source->id, $this->target->id);

    try {
        $job->handle($runner);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('queue broker down');
    }

    $restore = Restore::first();
    expect($restore)->not->toBeNull()
        ->and($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->completed_at)->not->toBeNull()
        ->and($restore->error)->toContain('queue broker down');

    Queue::assertNotPushed(RunRestoreJob::class);
});

it('failure before Restore row creation: no Restore row created, exception propagates', function (): void {
    Queue::fake();

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('destination connection refused'));

    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    $job = new RunMigrationJob($this->source->id, $this->target->id);

    try {
        $job->handle($runner);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('destination connection refused');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

/**
 * The reap call site is the wiring under test, not the reaper's own logic
 * (that is covered in tests/Feature/Restore/StaleInFlightRestoreReaperTest.php):
 * deleting `app(StaleInFlightRestoreReaper::class)->reap($target)` from
 * handle() makes this test fail — guard 7 still sees the stranded RUNNING row,
 * refuses the migration, and RunRestoreJob is never dispatched.
 */
it('reaps a stale in-flight restore on the target before the guard, unblocking the migration', function (): void {
    Queue::fake();

    config([
        'restore.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    Carbon::setTestNow(Carbon::now());

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    // Worker died mid-restore on the target: RUNNING, heartbeat 5s stale.
    $zombie = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andReturn($existingBackup);

    (new RunMigrationJob($this->source->id, $this->target->id))->handle($runner);

    // Reaped, so the partial unique index on restores no longer refuses …
    expect($zombie->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($zombie->fresh()->error)->toBe('orphaned run — process died mid-run; auto-reaped');

    // … and the migration's own Restore row is admitted and dispatched.
    $created = Restore::query()
        ->where('status', RestoreStatus::QUEUED)
        ->firstOrFail();

    expect($created->id)->not->toBe($zombie->id)
        ->and($created->target_server_id)->toBe($this->target->id);

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $created->id);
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

    $runner = Mockery::mock(BackupRunner::class);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap789',
    ]);
    $runner->shouldReceive('run')->once()->andReturn($backup);

    (new RunMigrationJob($this->source->id, $this->target->id))->handle($runner);

    expect(Restore::query()->where('status', RestoreStatus::QUEUED)->exists())->toBeTrue();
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

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);

    $restore = Restore::first();
    expect($restore)->not->toBeNull()
        ->and($restore->server_id)->toBe($this->source->id)
        ->and($restore->backup_id)->toBe($backup->id)
        ->and($restore->target_server_id)->toBe($this->target->id)
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue()
        ->and($restore->status)->toBe(RestoreStatus::QUEUED);

    Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
        return $dispatchedJob->restoreId === $restore->id;
    });
});

it('backup mode: source may be down — FAILED source is never contacted', function (): void {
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

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);

    $restore = Restore::first();
    expect($restore)->not->toBeNull()
        ->and($restore->server_id)->toBe($this->source->id)
        ->and($restore->backup_id)->toBe($backup->id)
        ->and($restore->target_server_id)->toBe($this->target->id)
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue()
        ->and($restore->status)->toBe(RestoreStatus::QUEUED);

    Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
        return $dispatchedJob->restoreId === $restore->id;
    });
});

it('backup mode: guard 7 refuses when QUEUED restore exists executing on target', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-guard-7',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('A QUEUED or RUNNING restore already exists executing on target');
    }

    expect(Restore::count())->toBe(1);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('backup mode: rejects invalid backups without creating a Restore row', function (string $type): void {
    Queue::fake();

    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $this->user->id]);
    $otherUserDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $otherUserRepository = BackupRepository::factory()->create([
        'backup_destination_id' => $otherUserDestination->id,
        'server_id' => $this->source->id,
        'path' => 'foreign/repo',
        'repository_password' => 'foreign-pass',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-reject',
    ]);

    match ($type) {
        'another_server' => $backup->update(['server_id' => $otherServer->id]),
        'not_completed' => $backup->update(['status' => BackupStatus::RUNNING]),
        'null_snapshot' => $backup->update(['snapshot_id' => null]),
        'empty_snapshot' => $backup->update(['snapshot_id' => '']),
        'foreign_user_destination' => $backup->update(['repository_id' => $otherUserRepository->id]),
    };

    $expected = match ($type) {
        'another_server' => "Backup {$backup->id} does not belong to source server {$this->source->id}",
        'not_completed' => "Backup {$backup->id} is not COMPLETED",
        'null_snapshot' => "Backup {$backup->id} has no snapshot id",
        'empty_snapshot' => "Backup {$backup->id} has no snapshot id",
        'foreign_user_destination' => "Backup {$backup->id} destination is not owned by the source user",
    };

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toBe($expected);
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
})->with([
    'another_server' => ['another_server'],
    'not_completed' => ['not_completed'],
    'null_snapshot' => ['null_snapshot'],
    'empty_snapshot' => ['empty_snapshot'],
    'foreign_user_destination' => ['foreign_user_destination'],
]);

it('backup mode: rejects a pruned backup without creating a Restore row', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain("Backup {$backup->id}")
            ->and($e->getMessage())->toContain('not restorable');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('backup mode: rejects a backup completed at or before its repository purge without creating a Restore row', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-purged',
        'completed_at' => now()->subDays(2),
    ]);

    $this->repository->update(['purged_at' => now()->subDay()]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain("Backup {$backup->id}")
            ->and($e->getMessage())->toContain('not restorable');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

describe('deployAfterRestore parameter', function (): void {
    it('with deployAfterRestore false creates Restore with deploy_after_restore false', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-deploy-false',
        ]);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')->never();

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, false))->handle($runner);

        $restore = Restore::first();
        expect($restore)->not->toBeNull()
            ->and($restore->deploy_after_restore)->toBeFalse();

        Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
            return $dispatchedJob->restoreId === $restore->id;
        });
    });

    it('with default deployAfterRestore true creates Restore with deploy_after_restore true', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-deploy-true',
        ]);

        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldReceive('run')->never();

        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);

        $restore = Restore::first();
        expect($restore)->not->toBeNull()
            ->and($restore->deploy_after_restore)->toBeTrue();

        Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
            return $dispatchedJob->restoreId === $restore->id;
        });
    });

    it('fresh mode with deployAfterRestore false creates Restore with deploy_after_restore false', function (): void {
        Queue::fake();

        $runner = Mockery::mock(BackupRunner::class);
        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-fresh-deploy-false',
        ]);

        $runner->shouldReceive('run')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::type(BackupDestination::class),
                Mockery::type(BackupPlan::class)
            )
            ->andReturn($backup);

        (new RunMigrationJob($this->source->id, $this->target->id, null, false))->handle($runner);

        $restore = Restore::first();
        expect($restore)->not->toBeNull()
            ->and($restore->deploy_after_restore)->toBeFalse();

        Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
            return $dispatchedJob->restoreId === $restore->id;
        });
    });

    it('fresh mode with default deployAfterRestore true creates Restore with deploy_after_restore true', function (): void {
        Queue::fake();

        $runner = Mockery::mock(BackupRunner::class);
        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-fresh-deploy-true',
        ]);

        $runner->shouldReceive('run')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::type(BackupDestination::class),
                Mockery::type(BackupPlan::class)
            )
            ->andReturn($backup);

        (new RunMigrationJob($this->source->id, $this->target->id))->handle($runner);

        $restore = Restore::first();
        expect($restore)->not->toBeNull()
            ->and($restore->deploy_after_restore)->toBeTrue();

        Queue::assertPushed(RunRestoreJob::class, function ($dispatchedJob) use ($restore) {
            return $dispatchedJob->restoreId === $restore->id;
        });
    });
});

it('the migration creates a restore from the chosen backup\'s repository', function (): void {
    Queue::fake();

    $this->repository->update(['path' => 'repo-path-a', 'repository_password' => 'repo-pass-a']);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-repo',
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);

    $restore = Restore::first();
    expect($restore)->not->toBeNull()
        ->and($restore->backup_id)->toBe($backup->id);

    // Repository identity is read from the backup row; transport coverage
    // lives in RestoreRunnerTest.
    $repository = BackupRepository::findOrFail($backup->repository_id);
    expect($repository->path)->toBe('repo-path-a')
        ->and($repository->repository_password)->toBe('repo-pass-a');
});

it('refuses an existing backup whose repository is owned by another user', function (): void {
    Queue::fake();

    $otherUser = User::factory()->create();
    $otherDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $otherRepository = BackupRepository::factory()->create([
        'backup_destination_id' => $otherDestination->id,
        'server_id' => $this->source->id,
        'path' => 'foreign/repo',
        'repository_password' => 'foreign-pass',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $otherRepository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-foreign',
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('destination is not owned by the source user');
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('refuses a pruned backup in existing-backup mode', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain("Backup {$backup->getKey()} is not restorable");
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

it('refuses a backup completed at or before repository purged_at in existing-backup mode', function (): void {
    Queue::fake();

    $purgedAt = now();
    $this->repository->update(['purged_at' => $purgedAt]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-purged',
        'completed_at' => $purgedAt,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')->never();

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id))->handle($runner);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain("Backup {$backup->getKey()} is not restorable");
    }

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});
