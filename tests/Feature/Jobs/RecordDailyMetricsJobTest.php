<?php

use App\Jobs\RecordDailyMetricsJob;
use App\Models\DailyMetricSnapshot;
use App\Models\Server;
use App\Models\User;
use App\Services\Metrics\MetricsCollector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
    ]);
});

function metricsServerMatches(Server $expected): Closure
{
    return fn (Server $actual): bool => $actual->id === $expected->id;
}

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

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->twice()
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    Log::spy();

    (new RecordDailyMetricsJob)->handle($collector);

    Log::shouldHaveReceived('info')
        ->with('RecordDailyMetricsJob: processed servers for user', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $this->user->id && $ctx['servers'] === 1))
        ->once();

    Log::shouldHaveReceived('info')
        ->with('RecordDailyMetricsJob: processed servers for user', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $user2->id && $ctx['servers'] === 1))
        ->once();
});

it('upserts one snapshot row per server per day', function (): void {
    $snapshotDate = Carbon::now()->startOfDay();

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    (new RecordDailyMetricsJob)->handle($collector);

    $snapshot = DailyMetricSnapshot::where('server_id', $this->server->id)
        ->where('recorded_at', $snapshotDate)
        ->first();

    expect($snapshot)->not->toBeNull()
        ->and($snapshot->classified_items)->toBe(10)
        ->and($snapshot->unknown_items)->toBe(1)
        ->and($snapshot->unknown_bytes)->toBe(1000)
        ->and($snapshot->included_bytes)->toBe(5000)
        ->and($snapshot->excluded_bytes)->toBe(2000);
});

it('updates existing snapshot when re-dispatched same day', function (): void {
    $snapshotDate = Carbon::now()->startOfDay();

    // First run
    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    (new RecordDailyMetricsJob)->handle($collector);

    // Second run same day with different metrics
    $collector2 = Mockery::mock(MetricsCollector::class);
    $collector2->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andReturn([
            'classified_items' => 20,
            'unknown_items' => 2,
            'unknown_bytes' => 2000,
            'included_bytes' => 6000,
            'excluded_bytes' => 3000,
            'restores_total' => 1,
            'restores_failed' => 0,
            'verification_runs_total' => 1,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => 100,
            'first_backup_seconds' => 3600,
        ]);

    (new RecordDailyMetricsJob)->handle($collector2);

    $snapshots = DailyMetricSnapshot::where('server_id', $this->server->id)
        ->where('recorded_at', $snapshotDate)
        ->get();

    expect($snapshots)->toHaveCount(1);

    $snapshot = $snapshots->first();
    expect($snapshot->classified_items)->toBe(20)
        ->and($snapshot->unknown_items)->toBe(2)
        ->and($snapshot->unknown_bytes)->toBe(2000)
        ->and($snapshot->included_bytes)->toBe(6000)
        ->and($snapshot->excluded_bytes)->toBe(3000)
        ->and($snapshot->restores_total)->toBe(1)
        ->and($snapshot->avg_rto_seconds)->toBe(100)
        ->and($snapshot->first_backup_seconds)->toBe(3600);
});

it('skips servers with non-connected status', function (): void {
    Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'pending',
    ]);
    Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'failed',
    ]);

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    Log::spy();

    (new RecordDailyMetricsJob)->handle($collector);

    Log::shouldHaveReceived('info')
        ->with('RecordDailyMetricsJob: processed servers for user', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $this->user->id && $ctx['servers'] === 1))
        ->once();
});

it('continues on collector exception and logs error', function (): void {
    $server2 = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
    ]);

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andThrow(new RuntimeException('collector failed'));
    $collector->shouldReceive('collect')
        ->with(Mockery::on(metricsServerMatches($server2)))
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    Log::spy();

    (new RecordDailyMetricsJob)->handle($collector);

    Log::shouldHaveReceived('error')
        ->with('RecordDailyMetricsJob: server snapshot failed', Mockery::on(fn (array $ctx): bool => $ctx['server_id'] === $this->server->id))
        ->once();

    $snapshot = DailyMetricSnapshot::where('server_id', $server2->id)
        ->where('recorded_at', Carbon::now()->startOfDay())
        ->first();

    expect($snapshot)->not->toBeNull();
});

it('skips users with no connected servers', function (): void {
    $emptyUser = User::factory()->create();
    Server::factory()->create([
        'user_id' => $emptyUser->id,
        'connection_status' => 'pending',
    ]);

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')->never();

    Log::spy();

    (new RecordDailyMetricsJob(userId: $emptyUser->id))->handle($collector);

    Log::shouldHaveReceived('info')
        ->with('RecordDailyMetricsJob: no connected servers for user', ['user_id' => $emptyUser->id])
        ->once();
});

it('respects explicit userId parameter', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'connection_status' => 'connected',
    ]);

    $collector = Mockery::mock(MetricsCollector::class);
    $collector->shouldReceive('collect')
        ->once()
        ->with(Mockery::on(metricsServerMatches($this->server)))
        ->andReturn([
            'classified_items' => 10,
            'unknown_items' => 1,
            'unknown_bytes' => 1000,
            'included_bytes' => 5000,
            'excluded_bytes' => 2000,
            'restores_total' => 0,
            'restores_failed' => 0,
            'verification_runs_total' => 0,
            'verification_runs_failed' => 0,
            'avg_rto_seconds' => null,
            'first_backup_seconds' => null,
        ]);

    (new RecordDailyMetricsJob(userId: $this->user->id))->handle($collector);

    expect(DailyMetricSnapshot::where('server_id', $otherServer->id)->count())->toBe(0);
});

it('job is queueable and forced onto the redis-long connection', function (): void {
    $job = new RecordDailyMetricsJob;

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->connection)->toBe('redis-long')
        ->and($job->queue)->toBe('cleanup');
});
