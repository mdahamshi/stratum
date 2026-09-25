<?php

use App\Enums\BackupStatus;
use App\Jobs\CleanupOldBackupsJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Feature tests for CleanupOldBackupsJob (scheduled restic forget --prune).
 */
beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
    $this->plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);
});

it('runs restic forget for a destination whose only server has backups', function (): void {
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subDay(),
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->with(Mockery::on(fn ($server) => $server->id === $this->server->id), Mockery::on(fn ($dest) => $dest->id === $this->destination->id), 7, 4, 12)
        ->andReturn(['snap-1', 'snap-2']);

    (new CleanupOldBackupsJob($this->user->id))->handle($runner);
});

it('runs restic forget once per server when multiple servers share a destination', function (): void {
    $olderServer = Server::factory()->create(['user_id' => $this->user->id]);
    Backup::factory()->create([
        'server_id' => $olderServer->id,
        'plan_id' => BackupPlan::factory()->create(['server_id' => $olderServer->id])->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subDays(10),
    ]);
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subDay(),
    ]);

    // A destination is shared: both servers' snapshots live in the same restic repo,
    // so each server must be forgotten exactly once and on its own. ResticWrapper::forget
    // stamps --host stratum-<serverId>, which is what keeps one server's forget from
    // pruning the other server's snapshots.
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')
        ->once()
        ->with(Mockery::on(fn ($server) => $server->id === $this->server->id), Mockery::on(fn ($dest) => $dest->id === $this->destination->id), 7, 4, 12)
        ->andReturn(['snap-new']);
    $runner->shouldReceive('forget')
        ->once()
        ->with(Mockery::on(fn ($server) => $server->id === $olderServer->id), Mockery::on(fn ($dest) => $dest->id === $this->destination->id), 7, 4, 12)
        ->andReturn(['snap-old']);

    (new CleanupOldBackupsJob($this->user->id))->handle($runner);
});

it('skips a destination with no backups for it', function (): void {
    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldNotReceive('forget');

    (new CleanupOldBackupsJob($this->user->id))->handle($runner);
});

it('skips a destination that belongs to another user', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $otherDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    Backup::factory()->create([
        'server_id' => $otherServer->id,
        'plan_id' => BackupPlan::factory()->create(['server_id' => $otherServer->id])->id,
        'destination_id' => $otherDestination->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subDay(),
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldNotReceive('forget');

    (new CleanupOldBackupsJob($this->user->id))->handle($runner);
});

it('rethrows runner exceptions after logging', function (): void {
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')->once()->andThrow(new RuntimeException('repo unreachable'));

    expect(fn () => (new CleanupOldBackupsJob($this->user->id))->handle($runner))
        ->toThrow(RuntimeException::class, 'repo unreachable');
});

it('iterates every user when no userId is given (scheduler context)', function (): void {
    $secondUser = User::factory()->create();
    $secondServer = Server::factory()->create(['user_id' => $secondUser->id]);
    $secondDestination = BackupDestination::factory()->create(['user_id' => $secondUser->id]);
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $this->plan->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Backup::factory()->create([
        'server_id' => $secondServer->id,
        'plan_id' => BackupPlan::factory()->create(['server_id' => $secondServer->id])->id,
        'destination_id' => $secondDestination->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('forget')->twice();

    (new CleanupOldBackupsJob)->handle($runner);
});

it('routes onto the redis-long connection and cleanup queue', function (): void {
    Queue::fake();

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
