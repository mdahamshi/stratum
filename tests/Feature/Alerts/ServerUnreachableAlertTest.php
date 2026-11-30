<?php

use App\Enums\AlertType;
use App\Exceptions\ConnectionException;
use App\Jobs\CollectStorageMeasurementsJob;
use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\RemoteInventoryDriftCheck;
use App\Services\Measurements\StorageMeasurementCollector;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

it('creates the server_unreachable alert when the collector throws a ConnectionException', function (): void {
    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')->andThrow(new ConnectionException('host unreachable'));

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $driftCheck = Mockery::mock(RemoteInventoryDriftCheck::class);

    (new CollectStorageMeasurementsJob($this->user->id))->handle($collector, $evaluator, $driftCheck);

    $alert = Alert::where('server_id', $this->server->id)
        ->where('dedup_key', 'server_unreachable:'.$this->server->id)
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->alert_type)->toBe(AlertType::SERVER_UNREACHABLE)
        ->and($alert->dedup_key)->toBe('server_unreachable:'.$this->server->id)
        ->and($alert->message)->toBe('Server unreachable — storage measurement failed')
        ->and($alert->context['error'])->toBe('host unreachable')
        ->and($alert->storage_item_id)->toBeNull();
});

it('creates no duplicate within the dedup window', function (): void {
    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')->andThrow(new ConnectionException('host unreachable'));

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $driftCheck = Mockery::mock(RemoteInventoryDriftCheck::class);

    (new CollectStorageMeasurementsJob($this->user->id))->handle($collector, $evaluator, $driftCheck);
    (new CollectStorageMeasurementsJob($this->user->id))->handle($collector, $evaluator, $driftCheck);

    expect(Alert::where('server_id', $this->server->id)
        ->where('dedup_key', 'server_unreachable:'.$this->server->id)
        ->count())->toBe(1);
});

it('deletes the open unreachable alert on a successful collect', function (): void {
    Alert::create([
        'server_id' => $this->server->id,
        'alert_type' => AlertType::SERVER_UNREACHABLE,
        'storage_item_id' => null,
        'message' => 'Server unreachable — storage measurement failed',
        'context' => ['error' => 'host unreachable'],
        'dedup_key' => 'server_unreachable:'.$this->server->id,
    ]);

    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')->andReturn([
        'items_measured' => 0,
        'volumes_measured' => 0,
        'mounts_measured' => 0,
    ]);

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $driftCheck = Mockery::mock(RemoteInventoryDriftCheck::class);
    $driftCheck->shouldReceive('check')->zeroOrMoreTimes();

    (new CollectStorageMeasurementsJob($this->user->id))->handle($collector, $evaluator, $driftCheck);

    expect(Alert::where('server_id', $this->server->id)
        ->where('alert_type', AlertType::SERVER_UNREACHABLE)
        ->exists())->toBeFalse();
});

it('creates no alert on a non-ConnectionException failure', function (): void {
    $collector = Mockery::mock(StorageMeasurementCollector::class);
    $collector->shouldReceive('collect')->andThrow(new RuntimeException('boom'));

    $evaluator = Mockery::mock(AlertEvaluator::class);
    $driftCheck = Mockery::mock(RemoteInventoryDriftCheck::class);

    (new CollectStorageMeasurementsJob($this->user->id))->handle($collector, $evaluator, $driftCheck);

    expect(Alert::where('server_id', $this->server->id)->count())->toBe(0);
});

it('defaults the unreachable dedup window to 24 hours', function (): void {
    expect(config('alerts.unreachable.dedup_hours'))->toBe(24);
});
