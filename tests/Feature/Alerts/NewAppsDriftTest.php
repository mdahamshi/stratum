<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\ServerConnectionStatus;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Alert;
use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\RemoteInventoryDriftCheck;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\ConnectionProbe;
use App\Services\StorageDiscoveryService;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

function makeNewAppsExecutor(string $psOutput, string $inspectOutput): ServerExecutor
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

it('creates a NEW_APPS alert for an unmatched workload container', function (): void {
    $ps = 'abc123';
    $inspect = '{"Name":"/pairdrop","Config":{"Image":"lscr.io/linuxserver/pairdrop:latest","Labels":{}},"Mounts":[]}';

    $executor = makeNewAppsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $service->check($this->server);

    $alert = Alert::query()
        ->where('server_id', $this->server->id)
        ->where('dedup_key', 'new_apps:'.$this->server->id)
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->alert_type)->toBe(AlertType::NEW_APPS)
        ->and($alert->message)->toBe('1 new app(s) detected — re-scan to classify.')
        ->and($alert->context['apps'])->toBe(['pairdrop'])
        ->and($alert->context['total'])->toBe(1);
});

it('creates no NEW_APPS alert when the container matches a known application', function (): void {
    Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => 'pairdrop',
    ]);

    $ps = 'abc123';
    $inspect = '{"Name":"/pairdrop","Config":{"Image":"lscr.io/linuxserver/pairdrop:latest","Labels":{}},"Mounts":[]}';

    $executor = makeNewAppsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $service->check($this->server);

    expect(Alert::query()
        ->where('server_id', $this->server->id)
        ->where('alert_type', AlertType::NEW_APPS)
        ->count())->toBe(0);
});

it('dedupes NEW_APPS alerts within the configured window', function (): void {
    $ps = 'abc123';
    $inspect = '{"Name":"/pairdrop","Config":{"Image":"lscr.io/linuxserver/pairdrop:latest","Labels":{}},"Mounts":[]}';

    $executor = makeNewAppsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $service->check($this->server);
    $service->check($this->server);

    expect(Alert::query()
        ->where('server_id', $this->server->id)
        ->where('dedup_key', 'new_apps:'.$this->server->id)
        ->count())->toBe(1);
});

it('clears an open NEW_APPS alert on a successful scan', function (): void {
    Alert::create([
        'server_id' => $this->server->id,
        'alert_type' => AlertType::NEW_APPS,
        'storage_item_id' => null,
        'message' => '1 new app(s) detected — re-scan to classify.',
        'context' => ['apps' => ['pairdrop'], 'total' => 1],
        'dedup_key' => sprintf('new_apps:%d', $this->server->id),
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
    expect(Alert::query()
        ->where('server_id', $server->id)
        ->where('alert_type', AlertType::NEW_APPS)
        ->exists())->toBeFalse();
});

it('treats a container matching only an archived application as new', function (): void {
    Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => 'pairdrop',
        'archived_at' => now(),
    ]);

    $ps = 'abc123';
    $inspect = '{"Name":"/pairdrop","Config":{"Image":"lscr.io/linuxserver/pairdrop:latest","Labels":{}},"Mounts":[]}';

    $executor = makeNewAppsExecutor($ps, $inspect);
    $service = new RemoteInventoryDriftCheck($executor);

    $service->check($this->server);

    $alert = Alert::query()
        ->where('server_id', $this->server->id)
        ->where('alert_type', AlertType::NEW_APPS)
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->context['apps'])->toBe(['pairdrop']);
});
