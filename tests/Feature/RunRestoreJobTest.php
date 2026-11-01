<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->destination = BackupDestination::factory()->create();
    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $this->restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
    ]);
});

it('implements ShouldQueue and carries the restore id', function (): void {
    $job = new RunRestoreJob($this->restore->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->restoreId)->toBe($this->restore->id);
});

it('flips QUEUED→RUNNING, delegates to runner, marks COMPLETED', function (): void {
    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->with(Mockery::type(Restore::class))
        ->andReturnUsing(function (Restore $restore): void {
            expect($restore->is($this->restore))->toBeTrue();
            $restore->update(['status' => RestoreStatus::COMPLETED]);
        });

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->once()
        ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
        ->andReturn(0);

    $job = new RunRestoreJob($this->restore->id);
    $job->handle($runner, $reaper);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::COMPLETED)
        ->and($this->restore->started_at)->not->toBeNull();
});

it('keeps the row RUNNING while the runner is in flight', function (): void {
    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andReturnUsing(function (Restore $restore): void {
            expect($restore->fresh()->status)->toBe(RestoreStatus::RUNNING);
            $restore->update(['status' => RestoreStatus::COMPLETED]);
        });

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->once()
        ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
        ->andReturn(0);

    $job = new RunRestoreJob($this->restore->id);
    $job->handle($runner, $reaper);
});

it('runner throwable: marks FAILED and rethrows', function (): void {
    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('restic restore failed'));

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->once()
        ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
        ->andReturn(0);

    $job = new RunRestoreJob($this->restore->id);

    try {
        $job->handle($runner, $reaper);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('restic restore failed');
    }

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::FAILED)
        ->and($this->restore->completed_at)->not->toBeNull()
        ->and($this->restore->error)->toContain('restic restore failed');
});

it('safety net: preserves runner-set error, never leaves RUNNING', function (): void {
    Log::shouldReceive('error')->once()->with(Mockery::type('string'), Mockery::type('array'));

    $runner = Mockery::mock(RestoreRunner::class);
    // Runner marked FAILED with a specific error but the throwable had nothing useful
    $runner->shouldReceive('run')
        ->once()
        ->andReturnUsing(function (Restore $restore): never {
            $restore->update([
                'status' => RestoreStatus::FAILED,
                'error' => 'detailed error from runner',
            ]);
            throw new RuntimeException('unhelpful');
        });

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->once()
        ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
        ->andReturn(0);

    $job = new RunRestoreJob($this->restore->id);

    try {
        $job->handle($runner, $reaper);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        // expected
    }

    $restore = $this->restore->fresh();

    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toBe('detailed error from runner');
});

it('skips entirely when restore is not QUEUED', function (): void {
    $this->restore->update(['status' => RestoreStatus::RUNNING]);

    Log::shouldReceive('warning')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    // Runner must never be invoked on a double-dispatch
    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')->never();

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')
        ->never();

    $job = new RunRestoreJob($this->restore->id);
    $job->handle($runner, $reaper);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::RUNNING);
});

it('can be dispatched with Queue::fake', function (): void {
    Queue::fake();

    RunRestoreJob::dispatch($this->restore->id);

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $this->restore->id);
});

it('routes onto the redis-long connection and restore queue', function (): void {
    Queue::fake();

    RunRestoreJob::dispatch($this->restore->id);

    Queue::assertPushedOn('restore', RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $this->restore->id);

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->connection === 'redis-long');
});
