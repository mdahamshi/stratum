<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Jobs\RunRestoreJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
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
        'destination_id' => $this->destination->id,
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
        'destination_id' => $this->destination->id,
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
        'destination_id' => $this->destination->id,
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
        'destination_id' => $this->destination->id,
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
        'destination_id' => $this->destination->id,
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
        'restore.max_run_seconds' => 10,
    ]);
    Carbon::setTestNow(Carbon::now());

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap789',
    ]);
    $runner->shouldReceive('run')->once()->andReturn($backup);

    (new RunMigrationJob($this->source->id, $this->target->id))->handle($runner);

    expect(Restore::query()->where('status', RestoreStatus::QUEUED)->exists())->toBeTrue();
});
