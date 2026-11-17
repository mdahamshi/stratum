<?php

use App\Contracts\ServerExecutor;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\ConnectionProbeFailedException;
use App\Exceptions\DiscoveryFailedException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\ConnectionProbe;
use App\Services\StorageDiscoveryService;
use Illuminate\Support\Facades\Log;

function runScanJob(
    Server $server,
    ?ConnectionProbe $probe = null,
    ?StorageDiscoveryService $discovery = null,
    ?ServerExecutor $executor = null,
    ?ClassificationRunner $classificationRunner = null,
    ?BackupPlanBuilder $builder = null,
): void {
    $probe ??= Mockery::mock(ConnectionProbe::class);
    $discovery ??= Mockery::mock(StorageDiscoveryService::class);
    $executor ??= Mockery::mock(ServerExecutor::class);
    $classificationRunner ??= Mockery::mock(ClassificationRunner::class)->shouldReceive('run')->andReturn(0)->getMock();
    $builder ??= Mockery::mock(BackupPlanBuilder::class);

    (new ServerDiscoveryJob($server))->handle($probe, $discovery, $executor, $classificationRunner, $builder);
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

test('a host key mismatch marks the server HOST_KEY_MISMATCH with the mismatch message and is swallowed', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new HostKeyMismatchException('key changed'));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::HOST_KEY_MISMATCH)
        ->and($server->last_scan_error)->toBe('The host key has changed since the last connection. This may indicate a MITM attack or a legitimate server reinstall. Explicit acceptance is required.');
});

test('a failed docker ps during discovery marks the server FAILED with the daemon-unreachable message, leaving stored items untouched', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')->create([
        'server_id' => $server->id,
        'is_stale' => false,
    ]);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    // What StorageDiscoveryService::discover() raises when `docker ps -q`
    // comes back non-zero (daemon down): a scan failure, never an empty host.
    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server)->andThrow(new DiscoveryFailedException(
        'docker ps -q failed (exit 1): Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?',
    ));

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Could not list containers on the host. The Docker daemon may be down or unreachable — check it and retry the scan.')
        ->and($item->refresh()->is_stale)->toBeFalse();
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

test('success path with factory-seeded StorageItems ends CONNECTED with a persisted BackupPlan whose items carry Classification rows', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => [],
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/config',
        'is_stale' => false,
    ]);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = app(ClassificationRunner::class);
    $builder = app(BackupPlanBuilder::class);

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED)
        ->and($server->last_scan_error)->toBeNull();

    $plan = BackupPlan::where('server_id', $server->id)->first();
    expect($plan)->not->toBeNull();

    $items = $plan->items;
    expect($items)->toHaveCount(1);

    $classification = Classification::find($items->first()->classification_id);
    expect($classification)->not->toBeNull()
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->tier)->toBe(Tier::CONFIDENT);
});

test('a server with zero storage items ends CONNECTED with no BackupPlan row and last_scan_error null', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = app(ClassificationRunner::class);
    $builder = app(BackupPlanBuilder::class);

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTED)
        ->and($server->last_scan_error)->toBeNull();

    expect(BackupPlan::where('server_id', $server->id)->count())->toBe(0);
});

test('a BackupPlanBuilder Throwable marks the server FAILED with plan build error message', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = Mockery::mock(ClassificationRunner::class);
    $classificationRunner->shouldReceive('run')->once()->andReturn(1);

    $builder = Mockery::mock(BackupPlanBuilder::class);
    $builder->shouldReceive('build')->once()->andThrow(new RuntimeException('database connection lost'));

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Scan failed during plan build: database connection lost');
});

test('a ClassificationRunner Throwable marks the server FAILED with classification error message', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = Mockery::mock(ClassificationRunner::class);
    $classificationRunner->shouldReceive('run')->once()->andThrow(new RuntimeException('engine crashed'));

    $builder = Mockery::mock(BackupPlanBuilder::class);
    $builder->shouldNotReceive('build');

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe('Scan failed during classification: engine crashed');
});

test('a second successful run appends a new plan with previous_plan_id equal to the first plan id', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => [],
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/config',
        'is_stale' => false,
    ]);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->twice()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->twice()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->twice()->with($server);

    $classificationRunner = app(ClassificationRunner::class);
    $builder = app(BackupPlanBuilder::class);

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    $firstPlan = BackupPlan::where('server_id', $server->id)->first();
    expect($firstPlan)->not->toBeNull()
        ->and($firstPlan->previous_plan_id)->toBeNull();

    $server->update(['connection_status' => 'connecting']);

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    $secondPlan = BackupPlan::where('server_id', $server->id)->latest('id')->first();
    expect($secondPlan)->not->toBeNull()
        ->and($secondPlan->previous_plan_id)->toBe($firstPlan->id)
        ->and($secondPlan->id)->not->toBe($firstPlan->id);
});

test('a probe throwing ConnectionProbeFailedException marks the server FAILED with the findmnt message and never discovers', function (): void {
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    $message = 'Could not read the host mount table (findmnt -J). Shared mounts cannot be detected until this works; install util-linux and retry (Debian/Ubuntu: apt install util-linux).';

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server)->andThrow(new ConnectionProbeFailedException($message));

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldNotReceive('discover');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    runScanJob($server, $probe, $discovery, $executor);

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::FAILED)
        ->and($server->last_scan_error)->toBe($message);
});

test('a discovery run transitions an advisory to STALE when the escalation condition no longer holds, and reopens to DETECTED when it holds again', function (): void {
    $hostFixture = [
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
                    ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ]],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
                ]],
            ],
        ],
    ];

    // STALE case: host is no longer a Proxmox guest, so the item no longer escalates.
    $server = Server::factory()->create(['connection_status' => 'connecting']);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
        'disk_layout' => $hostFixture['disk_layout'],
        'proxmox_storage_pools' => ['local-zfs'],
    ]);

    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'is_stale' => false,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'confirmed_run_at' => now(),
    ]);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = Mockery::mock(ClassificationRunner::class);
    $classificationRunner->shouldReceive('run')->once()->andReturn(0);

    $builder = Mockery::mock(BackupPlanBuilder::class);
    $builder->shouldNotReceive('build');

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    expect($advisory->refresh()->status)->toBe(DiskLayoutAdvisoryStatus::STALE);

    // Reopen case: item escalates again, so a stale advisory reopens to DETECTED.
    $server2 = Server::factory()->create(['connection_status' => 'connecting']);

    HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server2->id,
        'disk_layout' => $hostFixture['disk_layout'],
        'proxmox_storage_pools' => ['local-zfs'],
    ]);

    $application2 = Application::factory()->create(['server_id' => $server2->id]);
    $item2 = StorageItem::factory()->create([
        'server_id' => $server2->id,
        'application_id' => $application2->id,
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'is_stale' => false,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $advisory2 = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item2->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::STALE,
    ]);

    $probe2 = Mockery::mock(ConnectionProbe::class);
    $probe2->shouldReceive('probe')->once()->with($server2);

    $discovery2 = Mockery::mock(StorageDiscoveryService::class);
    $discovery2->shouldReceive('discover')->once()->with($server2);

    $executor2 = Mockery::mock(ServerExecutor::class);
    $executor2->shouldReceive('disconnect')->once()->with($server2);

    $classificationRunner2 = Mockery::mock(ClassificationRunner::class);
    $classificationRunner2->shouldReceive('run')->once()->andReturn(0);

    $builder2 = Mockery::mock(BackupPlanBuilder::class);
    $builder2->shouldNotReceive('build');

    runScanJob($server2, $probe2, $discovery2, $executor2, $classificationRunner2, $builder2);

    expect($advisory2->refresh()->status)->toBe(DiskLayoutAdvisoryStatus::DETECTED);
});

test('a discovery run creates exactly one DETECTED advisory carrying the host fact proxmox_guest_type for a flagged item with no advisory row', function (): void {
    $hostFixture = [
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
                    ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ]],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
                ]],
            ],
        ],
    ];

    $server = Server::factory()->create(['connection_status' => 'connecting']);

    HostFact::factory()->proxmoxGuest(ProxmoxGuestType::LXC)->create([
        'server_id' => $server->id,
        'disk_layout' => $hostFixture['disk_layout'],
        'proxmox_storage_pools' => ['local-zfs'],
    ]);

    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'is_stale' => false,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $probe = Mockery::mock(ConnectionProbe::class);
    $probe->shouldReceive('probe')->once()->with($server);

    $discovery = Mockery::mock(StorageDiscoveryService::class);
    $discovery->shouldReceive('discover')->once()->with($server);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect')->once()->with($server);

    $classificationRunner = Mockery::mock(ClassificationRunner::class);
    $classificationRunner->shouldReceive('run')->once()->andReturn(0);

    $builder = Mockery::mock(BackupPlanBuilder::class);
    $builder->shouldNotReceive('build');

    runScanJob($server, $probe, $discovery, $executor, $classificationRunner, $builder);

    $advisories = DiskLayoutAdvisory::where('storage_item_id', $item->id)->get();

    expect($advisories)->toHaveCount(1)
        ->and($advisories->first()->status)->toBe(DiskLayoutAdvisoryStatus::DETECTED)
        ->and($advisories->first()->proxmox_guest_type)->toBe(ProxmoxGuestType::LXC);
});
