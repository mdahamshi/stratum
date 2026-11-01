<?php

use App\Jobs\CleanupBackupRepositoryJob;
use App\Jobs\CleanupOldBackupsJob;
use App\Models\Backup;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

it('dispatches one CleanupBackupRepositoryJob per repository', function (): void {
    Queue::fake();

    $repository = BackupRepository::factory()->create([
        'server_id' => $this->server->id,
    ]);
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => $repository->id,
    ]);

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertPushed(CleanupBackupRepositoryJob::class, 1);
    Queue::assertPushed(CleanupBackupRepositoryJob::class, function (CleanupBackupRepositoryJob $job) use ($repository): bool {
        return $job->backupRepositoryId === $repository->getKey();
    });
});

it('dispatches one job per repository when multiple exist', function (): void {
    Queue::fake();

    $first = BackupRepository::factory()->create(['server_id' => $this->server->id]);
    $secondServer = Server::factory()->create(['user_id' => $this->user->id]);
    $second = BackupRepository::factory()->create(['server_id' => $secondServer->id]);

    Backup::factory()->create(['server_id' => $this->server->id, 'repository_id' => $first->id]);
    Backup::factory()->create(['server_id' => $secondServer->id, 'repository_id' => $second->id]);

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertPushed(CleanupBackupRepositoryJob::class, 2);
    Queue::assertPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $first->getKey());
    Queue::assertPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $second->getKey());
});

it('scopes repositories to the user', function (): void {
    Queue::fake();

    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $otherRepository = BackupRepository::factory()->create(['server_id' => $otherServer->id]);

    $repository = BackupRepository::factory()->create(['server_id' => $this->server->id]);
    Backup::factory()->create(['server_id' => $this->server->id, 'repository_id' => $repository->id]);

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertPushed(CleanupBackupRepositoryJob::class, 1);
    Queue::assertPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $repository->getKey());
    Queue::assertNotPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $otherRepository->getKey());
});

it('does not dispatch for a repository with no backups', function (): void {
    Queue::fake();

    $backed = BackupRepository::factory()->create(['server_id' => $this->server->id]);
    $unused = BackupRepository::factory()->create(['server_id' => $this->server->id]);

    Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => $backed->id,
    ]);

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertPushed(CleanupBackupRepositoryJob::class, 1);
    Queue::assertPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $backed->id);
    Queue::assertNotPushed(CleanupBackupRepositoryJob::class, fn (CleanupBackupRepositoryJob $job) => $job->backupRepositoryId === $unused->id);
});

it('dispatches no jobs when there are no repositories', function (): void {
    Queue::fake();

    (new CleanupOldBackupsJob($this->user->id))->handle();

    Queue::assertNotPushed(CleanupBackupRepositoryJob::class);
});

it('logs and skips when there are no users (empty-user log)', function (): void {
    // No users exist; ensure the warning path is taken.
    DB::table('users')->delete();

    $runner = Mockery::mock(BackupRunner::class);

    expect(fn () => (new CleanupOldBackupsJob)->handle($runner))->not->toThrow(Throwable::class);
});

it('routes onto the redis-long connection and cleanup queue', function (): void {
    Queue::fake();

    BackupRepository::factory()->create(['server_id' => $this->server->id]);

    CleanupOldBackupsJob::dispatch($this->user->id);

    Queue::assertPushedOn('cleanup', CleanupOldBackupsJob::class, function ($job) {
        return $job->userId === $this->user->id;
    });

    Queue::assertPushed(CleanupOldBackupsJob::class, function ($job) {
        return $job->connection === 'redis-long';
    });
});

it('implements ShouldQueue', function (): void {
    $job = new CleanupOldBackupsJob($this->user->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class);
});
