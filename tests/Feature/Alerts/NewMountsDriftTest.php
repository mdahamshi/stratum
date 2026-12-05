<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\ServerConnectionStatus;
use App\Jobs\CollectStorageMeasurementsJob;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\RemoteInventoryDriftCheck;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\ConnectionProbe;
use App\Services\Measurements\StorageMeasurementCollector;
use App\Services\StorageDiscoveryService;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

function makeNewMountsExecutor(string $psOutput, string $inspectOutput): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($psOutput, $inspectOutput): CommandResult {
            if ($command === 'docker ps -q') {
                return new CommandResult(0, $psOutput);
            }

            if (str_starts_with($command, 'docker inspect')) {
                return new CommandResult(0, $inspectOutput);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    return $executor;
}

it('test_creates_new_mounts_alert_when_a_remote_mount_is_unknown', function (): void {
    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/newmount","Destination":"/data"}]}';

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $count = $service->check($this->server);

    expect($count)->toBe(1);

    $alert = Alert::where('server_id', $this->server->id)
        ->where('dedup_key', 'new_mounts:'.$this->server->id)
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->alert_type)->toBe(AlertType::NEW_MOUNTS)
        ->and($alert->dedup_key)->toBe('new_mounts:'.$this->server->id)
        ->and($alert->message)->toBe('1 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.')
        ->and($alert->context['mounts'])->toContain('/srv/newmount')
        ->and($alert->context['total'])->toBe(1);
});

it('test_known_host_paths_and_volume_names_are_not_drift', function (): void {
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'host_path' => '/srv/known',
        'docker_volume_name' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'host_path' => null,
        'docker_volume_name' => 'knownvol',
    ]);

    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/known","Destination":"/data"},{"Type":"volume","Name":"knownvol","Source":"/var/lib/docker/volumes/knownvol/_data","Destination":"/vol"}]}';

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $count = $service->check($this->server);

    expect($count)->toBe(0);
    expect(Alert::where('server_id', $this->server->id)->count())->toBe(0);
});

it('test_owned_containers_and_dismissed_app_mounts_never_count_as_drift', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'staleapp',
        'slug' => 'staleapp',
        'archived_at' => now(),
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'host_path' => '/srv/stale',
        'is_stale' => true,
    ]);

    $ps = 'abc123 def456';
    $inspect = implode("\n", [
        '{"Name":"stratum-verify-foo","Config":{"Image":"nginx:alpine","Labels":{"com.stratum.managed":"true"}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/scratch","Destination":"/scratch"}]}',
        '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/stale","Destination":"/data"}]}',
    ]);

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $count = $service->check($this->server);

    expect($count)->toBe(0);
    expect(Alert::where('server_id', $this->server->id)->count())->toBe(0);
});

it('test_the_alert_dedupes_within_its_window', function (): void {
    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/newmount","Destination":"/data"}]}';

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $service->check($this->server);
    $service->check($this->server);

    expect(Alert::where('server_id', $this->server->id)->where('dedup_key', 'new_mounts:'.$this->server->id)->count())->toBe(1);
});

it('test_no_alert_when_nothing_new', function (): void {
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'host_path' => '/srv/known',
    ]);

    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/known","Destination":"/data"}]}';

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $count = $service->check($this->server);

    expect($count)->toBe(0);
    expect(Alert::where('server_id', $this->server->id)->count())->toBe(0);
});

it('test_the_hourly_job_runs_the_drift_check_and_creates_the_alert', function (): void {
    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/newmount","Destination":"/data"}]}';

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, ...$rest): CommandResult {
            if ($command === 'du -sb' || str_starts_with($command, 'du -sb')) {
                return new CommandResult(0, '');
            }

            if ($command === 'docker system df -v') {
                return new CommandResult(0, '');
            }

            if ($command === 'df -B1 -P') {
                return new CommandResult(0, '');
            }

            if ($command === 'docker ps -q') {
                return new CommandResult(0, 'abc123');
            }

            if (str_starts_with($command, 'docker inspect')) {
                return new CommandResult(0, '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/newmount","Destination":"/data"}]}');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    app()->instance(ServerExecutor::class, $executor);

    $driftCheck = new RemoteInventoryDriftCheck($executor);

    // Seed one storage item so the server exists with known mounts (none matching).
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'host_path' => '/srv/known',
    ]);

    (new CollectStorageMeasurementsJob($this->user->id))->handle(
        app(StorageMeasurementCollector::class),
        app(AlertEvaluator::class),
        $driftCheck,
    );

    expect(Alert::where('server_id', $this->server->id)->where('alert_type', AlertType::NEW_MOUNTS)->exists())->toBeTrue();
});

it('test_a_successful_scan_resolves_open_new_mounts_alerts', function (): void {
    Alert::create([
        'server_id' => $this->server->id,
        'alert_type' => AlertType::NEW_MOUNTS,
        'storage_item_id' => null,
        'message' => '1 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.',
        'context' => ['mounts' => ['/srv/newmount'], 'total' => 1],
        'dedup_key' => sprintf('new_mounts:%d', $this->server->id),
    ]);

    $server = $this->server;
    $server->update(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = Mockery::mock(ClassificationRunner::class);
    $classificationRunner->shouldReceive('run')->andReturn(0);

    $builder = Mockery::mock(BackupPlanBuilder::class);

    (new ServerDiscoveryJob($server))->handle($probe, $discovery, $executor, $classificationRunner, $builder);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED);
    expect(Alert::where('server_id', $server->id)->where('alert_type', AlertType::NEW_MOUNTS)->exists())->toBeFalse();
});

it('test_a_dismissed_new_mounts_key_produces_no_new_drift_alert', function (): void {
    AlertDismissal::query()->create([
        'server_id' => $this->server->id,
        'dedup_key' => 'new_mounts:'.$this->server->id,
    ]);

    $ps = 'abc123';
    $inspect = '{"Name":"/app","Config":{"Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/newmount","Destination":"/data"}]}';

    $executor = makeNewMountsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $count = $service->check($this->server);

    expect($count)->toBe(1);
    expect(Alert::where('server_id', $this->server->id)->where('alert_type', AlertType::NEW_MOUNTS)->count())->toBe(0);
});
