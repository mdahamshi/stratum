<?php

use App\Jobs\CollectStorageMeasurementsJob;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Measurements\StorageMeasurementCollector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

function serverMatches(Server $expected): Closure
{
    return fn (Server $actual): bool => $actual->id === $expected->id;
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
    ]);
});

it('fans out per user and per connected server', function (): void {
    $user2 = User::factory()->create();
    $server2 = Server::factory()->create([
        'user_id' => $user2->id,
        'connection_status' => 'connected',
    ]);

    Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'failed',
    ]);

    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')
        ->twice()
        ->andReturn([
            'items_measured' => 1,
            'volumes_measured' => 0,
            'mounts_measured' => 1,
        ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')
        ->twice()
        ->andReturn(collect());

    Log::spy();

    (new CollectStorageMeasurementsJob)->handle($collector, $evaluator);

    Log::shouldHaveReceived('info')
        ->with('CollectStorageMeasurementsJob: processed servers for user', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $this->user->id && $ctx['servers'] === 1))
        ->once();

    Log::shouldHaveReceived('info')
        ->with('CollectStorageMeasurementsJob: processed servers for user', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $user2->id && $ctx['servers'] === 1))
        ->once();
});

it('invokes AlertEvaluator once per measured server', function (): void {
    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(serverMatches($this->server)))
        ->andReturn([
            'items_measured' => 1,
            'volumes_measured' => 0,
            'mounts_measured' => 1,
        ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')
        ->once()
        ->with(Mockery::on(serverMatches($this->server)))
        ->andReturn(collect());

    (new CollectStorageMeasurementsJob)->handle($collector, $evaluator);
});

it('does not invoke evaluator when no items or mounts measured', function (): void {
    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(serverMatches($this->server)))
        ->andReturn([
            'items_measured' => 0,
            'volumes_measured' => 0,
            'mounts_measured' => 0,
        ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')->never();

    (new CollectStorageMeasurementsJob)->handle($collector, $evaluator);
});

it('continues on collector exception and logs error', function (): void {
    $server2 = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
    ]);

    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')
        ->with(Mockery::on(serverMatches($this->server)))
        ->andThrow(new RuntimeException('ssh failed'));
    $collector->shouldReceive('collect')
        ->with(Mockery::on(serverMatches($server2)))
        ->andReturn([
            'items_measured' => 1,
            'volumes_measured' => 0,
            'mounts_measured' => 1,
        ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')
        ->once()
        ->with(Mockery::on(serverMatches($server2)))
        ->andReturn(collect());

    Log::spy();

    (new CollectStorageMeasurementsJob)->handle($collector, $evaluator);

    Log::shouldHaveReceived('error')
        ->with('CollectStorageMeasurementsJob: server measurement failed', Mockery::on(fn (array $ctx): bool => $ctx['server_id'] === $this->server->id))
        ->once();
});

it('skips users with no connected servers', function (): void {
    $emptyUser = User::factory()->create();
    Server::factory()->create([
        'user_id' => $emptyUser->id,
        'connection_status' => 'pending',
    ]);

    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')->never();

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')->never();

    Log::spy();

    (new CollectStorageMeasurementsJob(userId: $emptyUser->id))->handle($collector, $evaluator);

    Log::shouldHaveReceived('info')
        ->with('CollectStorageMeasurementsJob: no connected servers for user', ['user_id' => $emptyUser->id])
        ->once();
});

it('respects explicit userId parameter', function (): void {
    $otherUser = User::factory()->create();
    Server::factory()->create([
        'user_id' => $otherUser->id,
        'connection_status' => 'connected',
    ]);

    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(serverMatches($this->server)))
        ->andReturn([
            'items_measured' => 1,
            'volumes_measured' => 0,
            'mounts_measured' => 1,
        ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $evaluator->shouldReceive('evaluate')
        ->once()
        ->with(Mockery::on(serverMatches($this->server)))
        ->andReturn(collect());

    (new CollectStorageMeasurementsJob(userId: $this->user->id))->handle($collector, $evaluator);
});

it('job is queueable and forced onto the redis-long connection', function (): void {
    $job = new CollectStorageMeasurementsJob;

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->connection)->toBe('redis-long')
        ->and($job->queue)->toBe('cleanup');
});
