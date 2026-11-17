<?php

use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Jobs\CleanupBackupRepositoryJob;
use App\Jobs\CleanupOldBackupsJob;
use App\Jobs\PurgeBackupRepositoryJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Support\BackupRepositoryPurgeLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $this->repository = BackupRepository::factory()->create([
        'server_id' => $this->server->id,
        'backup_destination_id' => $this->destination->id,
        'keep_daily' => 5,
        'keep_weekly' => 2,
        'keep_monthly' => 1,
    ]);
});

it('uses the repository retention values', function (): void {
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->with(
            Mockery::on(fn ($s) => $s->id === $this->server->id),
            Mockery::on(fn ($d) => $d->id === $this->destination->id),
            5,
            2,
            1,
            Mockery::on(fn ($r) => $r instanceof BackupRepository && $r->id === $this->repository->id),
        )
        ->andReturn([]);

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);
});

it('forgets the whole repository without a host', function (): void {
    $executor = null;
    // Exercise BackupRunner::forget with a repository: wrapper must be called with null host.
    $capturedHost = 'unset';
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('forget')
        ->once()
        ->andReturnUsing(function ($server, $env, $kd, $kw, $km, $host = 'not-passed') use (&$capturedHost) {
            $capturedHost = $host;

            return [];
        });

    $runner = new BackupRunner(
        Mockery::mock(ServerExecutor::class),
        new ResticRepository,
        Mockery::mock(DatabaseDumpEngine::class),
        Mockery::mock(ComposeStagingEngine::class),
        $wrapper,
        app(AuditLogger::class),
    );

    $runner->forget($this->server, $this->destination, 5, 2, 1, $this->repository);

    expect($capturedHost)->toBeNull();
});

it('no-ops when the repository row is missing', function (): void {
    Log::spy();

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldNotReceive('forget');

    (new CleanupBackupRepositoryJob(999999))->handle($runner);

    Log::shouldHaveReceived('info')->once();
});

it('one repository failure does not stop the dispatcher from enqueueing the others', function (): void {
    Queue::fake();

    $secondServer = Server::factory()->create(['user_id' => $this->user->id]);
    $secondRepository = BackupRepository::factory()->create([
        'server_id' => $secondServer->id,
        'backup_destination_id' => BackupDestination::factory()->create(['user_id' => $this->user->id])->id,
    ]);

    Backup::factory()->create(['repository_id' => $this->repository->id, 'server_id' => $this->repository->server_id]);
    Backup::factory()->create(['repository_id' => $secondRepository->id, 'server_id' => $secondRepository->server_id]);

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertPushed(CleanupBackupRepositoryJob::class, 2);
});

it('stamps pruned_at on the backup rows whose snapshot_id is in the returned list and leaves the others untouched', function (): void {
    $prunedSnapshots = ['snap-prune-1', 'snap-prune-2'];

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->andReturn($prunedSnapshots);

    $pruned1 = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-prune-1',
    ]);
    $pruned2 = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-prune-2',
    ]);
    $untouched = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-kept',
    ]);

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);

    expect($pruned1->fresh()->pruned_at)->not->toBeNull()
        ->and($pruned2->fresh()->pruned_at)->not->toBeNull()
        ->and($untouched->fresh()->pruned_at)->toBeNull();
});

it('no-ops when forget returns an empty list', function (): void {
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->andReturn([]);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-kept',
    ]);

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);

    expect($backup->fresh()->pruned_at)->toBeNull();
});

it('acquires the per-repository lock before forget --prune and releases it afterwards', function (): void {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('get')->once()->ordered()->andReturn(true);
    $lock->shouldReceive('release')->once()->ordered();

    Cache::shouldReceive('lock')
        ->once()
        ->with(BackupRepositoryPurgeLock::key($this->repository->id), BackupRepositoryPurgeLock::TTL)
        ->andReturn($lock);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->ordered()
        ->andReturn([]);

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);
});

it('skips forget --prune and logs when the per-repository lock is held', function (): void {
    Log::spy();

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('get')->once()->andReturn(false);
    $lock->shouldNotReceive('release');

    Cache::shouldReceive('lock')
        ->once()
        ->with(BackupRepositoryPurgeLock::key($this->repository->id), BackupRepositoryPurgeLock::TTL)
        ->andReturn($lock);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldNotReceive('forget');

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);

    Log::shouldHaveReceived('info')->once();
});

it('uses the same lock key for the purge job uniqueId and the cleanup job lock', function (): void {
    $capturedKey = null;

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('get')->once()->andReturn(true);
    $lock->shouldReceive('release')->once()->andReturnNull();

    Cache::shouldReceive('lock')
        ->once()
        ->with(Mockery::capture($capturedKey), Mockery::any())
        ->andReturn($lock);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')->once()->andReturn([]);

    (new CleanupBackupRepositoryJob($this->repository->id))->handle($runner);

    $purgeJob = new PurgeBackupRepositoryJob($this->repository->id, $this->user->id);

    expect($purgeJob->uniqueId())->toBe($capturedKey);
});
