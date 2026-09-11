<?php

use App\Contracts\ServerExecutor;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Server;
use App\Services\ConnectionProbe;
use App\Services\StorageDiscoveryService;
use Illuminate\Support\Facades\Log;

function runScanJob(Server $server, ?ConnectionProbe $probe = null, ?StorageDiscoveryService $discovery = null, ?ServerExecutor $executor = null): void
{
    $probe ??= Mockery::mock(ConnectionProbe::class);
    $discovery ??= Mockery::mock(StorageDiscoveryService::class);
    $executor ??= Mockery::mock(ServerExecutor::class);

    (new ServerDiscoveryJob($server))->handle($probe, $discovery, $executor);
}

test('a successful scan transitions CONNECTING -> DISCOVERING -> CONNECTED and disconnects the session', function (): void {

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED)
        ->and($server->last_scan_error)->toBeNull();
});

test('a connection failure marks the server FAILED and is swallowed, never rethrown', function (): void {
    Log::spy();

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new ConnectionException('refused'));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Could not connect to the host. Check the hostname and SSH port.');

    Log::shouldHaveReceived('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $context): bool => ($context['server_id'] ?? null) === $server->id));
});

test('an authentication failure marks the server FAILED with the auth-specific message', function (): void {

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new AuthenticationException('bad key'));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('SSH authentication failed. Check the SSH user and private key.');
});

test('a timeout failure marks the server FAILED with the timeout-specific message', function (): void {

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new TimeoutException('hung'));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('A command on the host timed out. The host may be slow or unreachable; try again.');
});

test('a discovery failure marks the server FAILED and still disconnects the session', function (): void {

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server)->andThrow(new ConnectionException('dropped mid-scan'));

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Could not connect to the host. Check the hostname and SSH port.');
});

test('an unexpected PHP-level failure marks the server FAILED with the real message so the UI is not stuck in DISCOVERING', function (): void {
    Log::spy();

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server)->andThrow(new RuntimeException('sprintf(): Argument #1 must be of type string, array given'));

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Scan failed unexpectedly: sprintf(): Argument #1 must be of type string, array given');

    Log::shouldHaveReceived('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::on(fn (array $context): bool => ($context['server_id'] ?? null) === $server->id));
});

test('a disconnect failure never masks the persisted FAILED state', function (): void {
    Log::spy();

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new ConnectionException('refused'));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server)->andThrow(new RuntimeException('dead session'));

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Could not connect to the host. Check the hostname and SSH port.');

    Log::shouldHaveReceived('error')
        ->with('ServerDiscoveryJob: scan failed', Mockery::on(fn (array $context): bool => ($context['server_id'] ?? null) === $server->id))
        ->once();

    Log::shouldHaveReceived('error')
        ->with('ServerDiscoveryJob: disconnect failed', Mockery::on(fn (array $context): bool => ($context['server_id'] ?? null) === $server->id))
        ->once();
});

test('the job is a no-op for a server that is already CONNECTED', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connected']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldNotReceive('probe');

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldNotReceive('disconnect');

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED);
});

test('the job is a no-op for a server another worker is mid-scan on', function (): void {
    $server = Server::factory()->create(['connection_status' => 'discovering']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldNotReceive('probe');

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldNotReceive('disconnect');

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::DISCOVERING);
});

test('the job is a no-op for a server that already failed', function (): void {
    $server = Server::factory()->create(['connection_status' => 'failed', 'last_scan_error' => 'previous']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldNotReceive('probe');

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldNotReceive('disconnect');

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('previous');
});

test('a PENDING server is claimable by the job and scans normally', function (): void {

    $server = Server::factory()->create(['connection_status' => 'pending']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED);
});
