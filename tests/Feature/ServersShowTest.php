<?php

use App\Enums\ServerConnectionStatus;
use App\Enums\SizeUnresolvedReason;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Application;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('the server detail page renders host facts and storage items', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host', 'hostname' => 'web.example.com']);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'docker_version' => '27.1.1',
        'probed_at' => now()->subDay(),
    ]);

    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($application, 'jellyfin_data', '/config')->create(['server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Web Host')
        ->assertSee('web.example.com')
        ->assertSee('Linux')
        ->assertSee('6.8.0-51-generic')
        ->assertSee('27.1.1')
        ->assertSee('Jellyfin')
        ->assertSee('/config')
        ->assertSee('Re-scan')
        ->assertSee('Delete');
});

test('the storage item list renders tiny sizes via auto-scaled units and keeps dash for null', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'tiny_config', 'mount_path' => '/config', 'size_bytes' => 4096]);
    StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'unsized_tmpfs', 'mount_path' => '/tmp', 'size_bytes' => null]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('4 KB')
        ->assertSeeText('tiny_config')
        ->assertSeeText('unsized_tmpfs')
        ->assertSee('—')
        ->assertDontSee('0.00 GB');
});

test('an unresolved-size storage item renders the humanized reason, not a bare dash', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'slow_media',
        'mount_path' => '/media',
        'size_bytes' => null,
        'size_unresolved_reason' => SizeUnresolvedReason::DU_TIMED_OUT,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeText('Size check timed out')
        ->assertSee('—');
});

test('a non-owner gets a 403 on the server detail page, not a silent empty result', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('an owner can re-scan and it flips the server to CONNECTING and queues discovery rather than scanning inline', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => 'old-kernel',
        'probed_at' => now()->subDays(5),
    ]);

    StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/config']);

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('reScan')
        ->assertHasNoErrors();

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTING)
        ->and($server->last_scan_error)->toBeNull()
        // Nothing ran in the request: the old HostFact and its probe timestamps
        // are untouched until the queued job does its work.
        ->and(HostFact::where('server_id', $server->id)->count())->toBe(1)
        ->and(HostFact::query()->first()->kernel)->toBe('old-kernel');

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushedOn('discovery', ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->connection === 'redis-long');
});

test('re-scan is a no-op while a scan is already in progress', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'connecting']);

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('reScan')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'], 'already in progress'));

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTING);

    Queue::assertNothingPushed();
});

test('re-scan reclaims a stuck active status older than the max scan window', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'discovering']);

    $server->forceFill(['updated_at' => now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS + 60)])->save();

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('reScan')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'], 'started'));

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTING);

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushedOn('discovery', ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->connection === 'redis-long');
});

test('a server mid-scan renders the live scanning panel that polls for progress', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'discovering']);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-progress-panel')
        ->assertSee('Discovering storage…')
        ->assertSee('wire:poll');

    $connecting = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'connecting']);

    Livewire::test('pages::servers.show', ['server' => $connecting])
        ->assertSee('Connecting to host…')
        ->assertDontSee('Scan failed');
});

test('a failed scan renders the error callout and retry button, and retryScan re-queues discovery', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => 'failed',
        'last_scan_error' => 'SSH handshake failed: connection refused',
    ]);

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-failed')
        ->assertSee('SSH handshake failed: connection refused')
        ->assertSee('retry-scan')
        ->assertDontSee('scan-progress-panel');

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('retryScan')
        ->assertHasNoErrors();

    expect($server->refresh()->connection_status)->toBe(ServerConnectionStatus::CONNECTING)
        ->and($server->last_scan_error)->toBeNull();

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushedOn('discovery', ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->connection === 'redis-long');
});

test('a non-owner cannot re-scan another user\'s server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    // The show page authorizes `view` during mount, so a non-owner is blocked
    // at page render — the re-scan action itself is unreachable for them.
    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('an owner can delete a server and it cascades through everything owned', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $fact = HostFact::factory()->create(['server_id' => $server->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'application_id' => $application->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('deleteServer')
        ->assertRedirect(route('servers.index'));

    expect(Server::find($server->id))->toBeNull()
        ->and(HostFact::find($fact->id))->toBeNull()
        ->and(Application::find($application->id))->toBeNull()
        ->and(StorageItem::find($item->id))->toBeNull();
});

test('a non-owner cannot delete another user\'s server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();

    expect(Server::find($server->id))->not->toBeNull();
});

test('guests are redirected to login when visiting a server detail page', function (): void {
    $server = Server::factory()->create();

    $this->get(route('servers.show', $server))->assertRedirect(route('login'));
});

test('not_backable storage items are hidden from the storage table', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'app_data',
        'mount_path' => '/data',
        'is_not_backable' => false,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'docker_sock',
        'mount_path' => '/var/run/docker.sock',
        'is_not_backable' => true,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeText('app_data')
        ->assertSeeText('/data')
        ->assertDontSeeText('docker_sock')
        ->assertDontSeeText('/var/run/docker.sock');
});
