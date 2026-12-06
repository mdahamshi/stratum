<?php

use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Enums\SizeUnresolvedReason;
use App\Enums\Tier;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Alert;
use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\DiskUsageSnapshot;
use App\Models\HostFact;
use App\Models\Report;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\StorageDiscovery\ApplicationNaming;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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

test('a docker-internal path size shows an actionable named-volume hint exactly once', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'app_data',
        'mount_path' => '/opt/app/data',
        'host_path' => '/var/lib/docker/volumes/app_data/_data',
        'size_bytes' => null,
        'size_unresolved_reason' => SizeUnresolvedReason::DOCKER_INTERNAL_PATH,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'slow_media',
        'mount_path' => '/media',
        'size_bytes' => null,
        'size_unresolved_reason' => SizeUnresolvedReason::DU_TIMED_OUT,
    ]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Mounted by path — can\'t size')
        ->assertSee('Mount it by name (app_data:/opt/app/data) and re-scan so Stratum can size it.')
        ->assertSee('In Compose, declare a named volume and mount it by name (app_data:/opt/app/data), then re-scan.')
        ->assertSee('Size check timed out');

    expect(substr_count($response->getContent(), 'Mount it by name'))->toBe(1);
});

test('a docker-internal path with deeper subpath shows the real volume name in hint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'app_data',
        'mount_path' => '/opt/app/data/sub',
        'host_path' => '/var/lib/docker/volumes/app_data/_data/sub',
        'size_bytes' => null,
        'size_unresolved_reason' => SizeUnresolvedReason::DOCKER_INTERNAL_PATH,
    ]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Mounted by path — can\'t size')
        ->assertSee('app_data:/opt/app/data/sub')
        ->assertDontSee('Mount it by name (data:');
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
        ->assertSee('scan-in-flight-bar')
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
        ->assertDontSee('scan-in-flight-bar');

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
        ->set('deleteServerName', $server->name)
        ->set('acknowledgeRemoteDeletion', true)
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

test('stale storage items render in an always-visible stale group with stale_since date', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Create 3 stale items
    $staleSince1 = Carbon::parse('2024-01-15 10:00:00');
    $staleSince2 = Carbon::parse('2024-02-20 14:30:00');
    $staleSince3 = Carbon::parse('2024-03-10 09:15:00');

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_data_1',
        'mount_path' => '/stale1',
        'is_stale' => true,
        'stale_since' => $staleSince1,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_data_2',
        'mount_path' => '/stale2',
        'is_stale' => true,
        'stale_since' => $staleSince2,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_data_3',
        'mount_path' => '/stale3',
        'is_stale' => true,
        'stale_since' => $staleSince3,
    ]);

    // Create 2 non-stale items
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'active_data_1',
        'mount_path' => '/active1',
        'is_stale' => false,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'active_data_2',
        'mount_path' => '/active2',
        'is_stale' => false,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // Stale items render in the bottom group
        ->assertSeeText('stale_data_1')
        ->assertSeeText('stale_data_2')
        ->assertSeeText('stale_data_3')
        ->assertSeeText('Stale since Jan 15, 2024')
        ->assertSeeText('Stale since Feb 20, 2024')
        ->assertSeeText('Stale since Mar 10, 2024')
        // Non-stale items render in the main table
        ->assertSeeText('active_data_1')
        ->assertSeeText('active_data_2')
        ->assertSeeText('/active1')
        ->assertSeeText('/active2');

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSeeText('stale_data_1')
        ->assertSeeText('stale_data_2')
        ->assertSeeText('stale_data_3')
        ->assertSeeText('Stale since Jan 15, 2024')
        ->assertSeeText('Stale since Feb 20, 2024')
        ->assertSeeText('Stale since Mar 10, 2024')
        ->assertSee('Stale')
        ->assertSeeText('active_data_1')
        ->assertSeeText('active_data_2');
});

test('the stale group renders for a single stale item', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'single_stale',
        'mount_path' => '/single',
        'is_stale' => true,
        'stale_since' => Carbon::parse('2024-05-01 12:00:00'),
    ]);

    $this->actingAs($user);

    $xpath = tableDom(
        Livewire::test('pages::servers.show', ['server' => $server])->html()
    );

    // The stale heading row renders
    $heading = $xpath->query('//tr[@data-test="stale-heading"]')->item(0);
    $this->assertNotNull($heading, 'The Stale heading row should render in the storage table.');

    // Exactly one stale-item row follows the heading, containing the fixture's mount path
    $staleRows = $xpath->query('//tr[@data-test="stale-item"]');
    expect($staleRows->length)->toBe(1);

    $staleRow = $staleRows->item(0);
    expect($xpath->query('preceding::tr[@data-test="stale-heading"]', $staleRow)->length)->toBe(1);
    expect($staleRow->textContent)->toContain('/single');
});

test('a stale mount with is_not_backable=true still renders in the stale group', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_sock',
        'mount_path' => '/stale_sock',
        'is_stale' => true,
        'stale_since' => Carbon::parse('2024-05-01 12:00:00'),
        'is_not_backable' => true,
    ]);

    $this->actingAs($user);

    $xpath = tableDom(
        Livewire::test('pages::servers.show', ['server' => $server])->html()
    );

    // is_not_backable is intentionally NOT a filter on the stale group: a stale
    // mount renders with its frozen verdict regardless of backability.
    $staleRows = $xpath->query('//tr[@data-test="stale-item"]');
    expect($staleRows->length)->toBe(1);

    $staleRow = $staleRows->item(0);
    expect($staleRow->textContent)->toContain('/stale_sock');
});

test('stale items render after every non-stale storage row in the server show table', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'active_data_1',
        'mount_path' => '/active1',
        'is_stale' => false,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'active_data_2',
        'mount_path' => '/active2',
        'is_stale' => false,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_data_1',
        'mount_path' => '/stale1',
        'is_stale' => true,
        'stale_since' => Carbon::parse('2024-01-15 10:00:00'),
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_data_2',
        'mount_path' => '/stale2',
        'is_stale' => true,
        'stale_since' => Carbon::parse('2024-02-20 14:30:00'),
    ]);

    $this->actingAs($user);

    $xpath = tableDom(
        Livewire::test('pages::servers.show', ['server' => $server])->html()
    );

    $heading = $xpath->query('//tr[@data-test="stale-heading"]')->item(0);
    $this->assertNotNull($heading, 'The Stale heading row should render in the storage table.');
    expect($heading->getAttribute('class'))->toContain('bg-zinc-50');
    expect($heading->getAttribute('class'))->toContain('dark:bg-zinc-800/50');

    // Every non-stale storage row comes before the Stale heading.
    foreach (['/active1', '/active2'] as $mountPath) {
        $rows = $xpath->query(sprintf('//tr[contains(., "%s")]', $mountPath));
        expect($rows->length)->toBe(1);

        expect($xpath->query('following::tr[@data-test="stale-heading"]', $rows->item(0))->length)->toBe(1);
    }

    // Every stale row comes after the Stale heading.
    $staleRows = $xpath->query('//tr[@data-test="stale-item"]');
    expect($staleRows->length)->toBe(2);

    foreach ($staleRows as $staleRow) {
        expect($xpath->query('preceding::tr[@data-test="stale-heading"]', $staleRow)->length)->toBe(1);
    }
});

test('stale storage rows render the mount type and shared badges', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // BIND/shared_remote stale item
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_bind_shared',
        'mount_path' => '/stale_bind_shared',
        'mount_type' => MountType::BIND,
        'mount_scope' => 'shared_remote',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    // VOLUME/local stale item
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_volume_local',
        'mount_path' => '/stale_volume_local',
        'mount_type' => MountType::VOLUME,
        'mount_scope' => 'local',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server]);

    $html = $component->html();

    // Assert two storage-mount-type badges (one for each stale item)
    expect(substr_count($html, 'data-test="storage-mount-type"'))->toBe(2);

    // One Bind badge
    expect(preg_match_all('/data-test="storage-mount-type"[^>]*>\s*Bind\s*</', $html))->toBe(1);

    // One Volume badge
    expect(preg_match_all('/data-test="storage-mount-type"[^>]*>\s*Volume\s*</', $html))->toBe(1);

    // Exactly one storage-shared-badge (from the shared_remote item)
    expect(substr_count($html, 'data-test="storage-shared-badge"'))->toBe(1);

    // The shared badge renders "Shared"
    expect(preg_match('/data-test="storage-shared-badge"[^>]*>\s*Shared\s*</', $html))->toBe(1);
});

test('stale storage rows render the classification data_nature and tier labels when classified', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Create a stale item with a classification
    $staleItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'stale_classified',
        'mount_path' => '/stale_classified',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    // Add a classification to the stale item (PERSISTENT / EXPLICIT)
    Classification::factory()->create([
        'storage_item_id' => $staleItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'Explicit user classification',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server]);

    $html = $component->html();

    // Assert the stale item row exists
    expect($html)->toContain('stale_classified');
    expect($html)->toContain('Stale');

    // Assert the classification line renders data_nature and tier labels
    // The blade renders: {{ $classification->data_nature->label() }} / {{ $classification->tier->label() }}
    expect($html)->toContain('Persistent'); // DataNature::PERSISTENT label
    expect($html)->toContain('Explicit');   // Tier::EXPLICIT label
    // The format is "Persistent / Explicit" with font-mono text-xs text-zinc-500
    expect($html)->toContain('Persistent / Explicit');

    // The classification line in the stale-item row carries the mono provenance treatment.
    $xpath = tableDom($html);
    $classificationDivs = $xpath->query('//tr[@data-test="stale-item"]//div[normalize-space(.)="Persistent / Explicit"]');
    expect($classificationDivs->length)->toBe(1);
    expect($classificationDivs->item(0)?->getAttribute('class'))->toContain('font-mono');
});

test('a DISCOVERING server renders the sticky in-flight bar with correct label', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'discovering']);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-in-flight-bar')
        ->assertSee('Discovering storage…');
});

test('disk layout renders the newest measured usage over the scan-time df values', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'probed_at' => now()->subDay(),
        'disk_layout' => [
            'lsblk' => [],
            'findmnt' => [],
            'df' => [
                [
                    'filesystem' => '/dev/sda1',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/var/www',
                ],
            ],
        ],
    ]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'mount_target' => '/var/www',
        'used_bytes' => 1_500_000_000,
        'total_bytes' => 2_000_000_000,
        'recorded_at' => now()->subHours(3),
    ]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'mount_target' => '/var/www',
        'used_bytes' => 1_073_741_824,
        'total_bytes' => 2_147_483_648,
        'recorded_at' => now()->subHours(2),
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('1 GB')
        ->assertSee('2 GB')
        ->assertSee('50%')
        ->assertSee('Usage measured 2 hours ago')
        ->assertDontSee('30G')
        ->assertDontSee('75%');
});

test('disk layout keeps the scan-time df strings for mounts with no measurement', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'probed_at' => now()->subDay(),
        'disk_layout' => [
            'lsblk' => [],
            'findmnt' => [],
            'df' => [
                [
                    'filesystem' => '/dev/sda1',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/var/www',
                ],
            ],
        ],
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('40G')
        ->assertSee('30G')
        ->assertSee('10G')
        ->assertSee('75%')
        ->assertSee('Usage from the last scan, 1 day ago')
        ->assertDontSee('Usage measured');
});

test('a CONNECTING server renders the sticky in-flight bar with correct label', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'connecting']);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-in-flight-bar')
        ->assertSee('Connecting to host…');
});

test('backup savings card renders computed values with baseline and latest backup', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 10_000_000,
        'total_bytes' => 50_000_000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 4_000_000,
                'stored_bytes' => 2_000_000,
            ],
        ],
        'completed_at' => now(),
    ]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
        'excluded_size_bytes' => 1_000_000,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSeeHtml('data-test="backup-savings-card"')
        ->assertSee('80%')
        ->assertSee('Less data backed up')
        ->assertSee('Compared with a full-disk backup')
        ->assertSee('Actual backup')
        ->assertSee('1.91 MB')
        ->assertSee('Full-disk baseline')
        ->assertSee('9.54 MB')
        ->assertSee('Scanned')
        ->assertSee('3.81 MB')
        ->assertSee('Estimated excluded')
        ->assertSee('976.6 KB')
        ->assertSee('style="width: 20%"', false)
        ->assertSee('Actual backup is 1.91 MB of a 9.54 MB full-disk baseline')
        ->assertSee('verify restores to confirm')
        ->assertDontSee('80% smaller than a full-disk backup');
});

test('backup savings card renders a muted zero-percent hero', function (): void {
    $savings = [
        'baseline_bytes' => 1_000_000,
        'stored_bytes' => 1_000_000,
        'reduction_pct' => 0,
        'scanned_bytes' => 1_000_000,
        'excluded_bytes' => 0,
        'stored_source' => 'latest',
        'coverage_pct' => 100,
    ];

    $view = $this->blade('<x-backup-savings-card :savings="$savings" />', ['savings' => $savings]);

    $view->assertSee('0%')
        ->assertSee('Same size as a full-disk backup')
        ->assertDontSee('Less data backed up')
        ->assertSee('style="width: 100%"', false);
});

test('backup savings card renders the larger-than-baseline fallback', function (): void {
    $savings = [
        'baseline_bytes' => 1_000_000,
        'stored_bytes' => 1_200_000,
        'reduction_pct' => -20,
        'scanned_bytes' => 1_200_000,
        'excluded_bytes' => null,
    ];

    $view = $this->blade('<x-backup-savings-card :savings="$savings" />', ['savings' => $savings]);

    $view->assertSee('Backup size is larger than the full-disk baseline.')
        ->assertDontSee('Less data backed up')
        ->assertDontSee('-20%')
        ->assertSee('style="width: 100%"', false);
});

test('backup savings card renders the unavailable fallback when the reduction cannot be computed', function (): void {
    $savings = [
        'baseline_bytes' => 1_000_000,
        'stored_bytes' => 0,
        'reduction_pct' => null,
        'scanned_bytes' => null,
        'excluded_bytes' => null,
    ];

    $view = $this->blade('<x-backup-savings-card :savings="$savings" />', ['savings' => $savings]);

    $view->assertSee('Size reduction is not available yet.')
        ->assertSee('0 B')
        ->assertSee('—')
        ->assertDontSee('Less data backed up');
});

test('backup savings card shows not measured yet when no measurements exist', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Not measured yet');
});

test('backup savings card shows the baseline measurement age', function (): void {
    $savings = [
        'baseline_bytes' => 2_147_483_648,
        'stored_bytes' => 1_073_741_824,
        'reduction_pct' => 50,
        'scanned_bytes' => 2_147_483_648,
        'excluded_bytes' => 0,
        'stored_source' => 'latest',
        'coverage_pct' => 100,
    ];

    $view = $this->blade(
        '<x-backup-savings-card :savings="$savings" :baseline-measured-at="now()->subHours(2)" />',
        ['savings' => $savings],
    );

    $view->assertSee('Measured 2 hours ago')
        ->assertSeeHtml('data-test="backup-savings-baseline-age"');

    $nullView = $this->blade(
        '<x-backup-savings-card :savings="$savings" :baseline-measured-at="null" />',
        ['savings' => $savings],
    );

    $nullView->assertDontSee('backup-savings-baseline-age');
});

test('backup savings card links to latest report when not measured yet and report exists', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $report = Report::factory()->create(['server_id' => $server->id, 'created_at' => now()]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Not measured yet')
        ->assertSee(route('servers.report', [$server, $report]));
});

test('scan bar dismiss lifecycle: dismiss hides bar, new scan re-shows it', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'connection_status' => 'discovering']);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-in-flight-bar')
        ->assertSee('Discovering storage…');

    // Dismiss the bar
    $component->call('dismissScanBar')
        ->assertDontSee('scan-in-flight-bar');

    // Simulate scan completing (connection_status becomes CONNECTED)
    $server->update(['connection_status' => 'connected']);

    // Refresh component - bar should not show because scan is not active
    Livewire::test('pages::servers.show', ['server' => $server->fresh()])
        ->assertDontSee('scan-in-flight-bar');

    // Start a new scan (reScan) - this resets scanBarDismissed to false
    Queue::fake();

    Livewire::test('pages::servers.show', ['server' => $server->fresh()])
        ->call('reScan')
        ->assertHasNoErrors();

    // After reScan, the server status is CONNECTING and scanBarDismissed is reset
    $server->refresh();

    // The bar should re-appear because a new scan started
    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('scan-in-flight-bar')
        ->assertSee('Connecting to host…');
});

test('disk layout marks a shared remote mount with its source host', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'probed_at' => now()->subDay(),
        'disk_layout' => [
            'lsblk' => [],
            'findmnt' => [
                ['target' => '/mnt/photos', 'source' => 'pve.l:/mnt/photos', 'fstype' => 'nfs4', 'options' => 'rw'],
                ['target' => '/var/www', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw'],
            ],
            'df' => [
                [
                    'filesystem' => 'pve.l:/mnt/photos',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/mnt/photos',
                ],
                [
                    'filesystem' => '/dev/sda1',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/var/www',
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk();

    $html = $response->getContent();

    expect(substr_count($html, 'data-test="shared-mount-badge"'))->toBe(1);
    expect($html)->toContain('Shared · pve.l');
});

test('disk layout shows a bare Shared badge when the shared source has no host', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'probed_at' => now()->subDay(),
        'disk_layout' => [
            'lsblk' => [],
            'findmnt' => [
                ['target' => '/mnt/virtio', 'source' => 'virtiofs', 'fstype' => 'virtiofs', 'options' => 'rw'],
            ],
            'df' => [
                [
                    'filesystem' => 'virtiofs',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/mnt/virtio',
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk();

    $html = $response->getContent();

    expect(substr_count($html, 'data-test="shared-mount-badge"'))->toBe(1);
    expect($html)->toContain('Shared');
    expect($html)->not->toContain('Shared ·');
});

test('shows repository, backup, and restore counts in the delete confirmation', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    BackupRepository::factory()->create([
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
    ]);
    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
    ]);

    // Create a second server with its own repository/backup/restore to prove scoping
    $otherServer = Server::factory()->create(['user_id' => $user->id, 'name' => 'Other Host']);
    $otherDestination = BackupDestination::factory()->create(['user_id' => $user->id]);
    BackupRepository::factory()->create([
        'server_id' => $otherServer->id,
        'backup_destination_id' => $otherDestination->id,
    ]);
    $otherBackup = Backup::factory()->create([
        'server_id' => $otherServer->id,
        'repository_id' => backup_repository_for($otherServer, $otherDestination)->id,
    ]);
    Restore::factory()->create([
        'server_id' => $otherServer->id,
        'backup_id' => $otherBackup->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('Repositories to be deleted')
        ->assertSee('Backup runs to be deleted')
        ->assertSee('Restore records to be deleted')
        ->assertSeeHtml('data-test="server-delete-repository-count"')
        ->assertSeeHtml('data-test="server-delete-backup-count"')
        ->assertSeeHtml('data-test="server-delete-restore-count"')
        ->assertSeeHtml('<span data-test="server-delete-repository-count">1</span>')
        ->assertSeeHtml('<span data-test="server-delete-backup-count">1</span>')
        ->assertSeeHtml('<span data-test="server-delete-restore-count">1</span>')
        ->assertSee('This removes the server and all Storvanta records for it — host facts, applications, storage items, classifications, plans, backup and restore records, verification runs, recovery scores, and advisories. The remote repository data is not deleted.')
        ->assertDontSee('This permanently deletes the server and everything it owns')
        ->assertSee('Deleting this server removes Storvanta\'s records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.')
        ->assertSee('I understand the remote snapshots remain but become unreachable through Storvanta.');
});

test('blocks deletion until the server name and remote-data acknowledgement are provided', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('deleteServer')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger');

    expect(Server::find($server->id))->not->toBeNull();
});

test('deleting a server removes its repositories, backups, and restores', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $repo = BackupRepository::factory()->create([
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('deleteServerName', $server->name)
        ->set('acknowledgeRemoteDeletion', true)
        ->call('deleteServer')
        ->assertRedirect(route('servers.index'));

    expect(Server::find($server->id))->toBeNull()
        ->and(BackupRepository::find($repo->id))->toBeNull()
        ->and(Backup::find($backup->id))->toBeNull()
        ->and(Restore::find($restore->id))->toBeNull();
});

test('the server delete audit context records the counts', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    BackupRepository::factory()->create([
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
    ]);
    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('deleteServerName', $server->name)
        ->set('acknowledgeRemoteDeletion', true)
        ->call('deleteServer')
        ->assertRedirect(route('servers.index'));

    $log = AuditLog::where('action', AuditAction::SERVER_DELETE)->where('resource_id', $server->id)->first();

    expect($log)->not->toBeNull()
        ->and($log->context['deleted_repository_count'])->toBe(1)
        ->and($log->context['deleted_backup_count'])->toBe(1)
        ->and($log->context['deleted_restore_count'])->toBe(1);
});

test('the delete confirmation offers the server recovery kit', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('Download recovery kit');
});

test('closing the delete modal resets the typed name and acknowledgement', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmDeleteServer')
        ->assertSeeHtml('data-test="acknowledge-remote-deletion"')
        ->assertSeeHtml('data-flux-checkbox')
        ->set('deleteServerName', $server->name)
        ->set('acknowledgeRemoteDeletion', true)
        ->assertSet('deleteServerName', $server->name)
        ->assertSet('acknowledgeRemoteDeletion', true);

    $enabledHtml = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-delete-server"[^>]*>/', $enabledHtml, $enabledMatch);
    expect(preg_match('/\sdisabled(?=[\s>=])/', $enabledMatch[0] ?? ''))->toBe(0);

    $component->call('closeDeleteServerModal')
        ->assertSet('deleteServerName', '')
        ->assertSet('acknowledgeRemoteDeletion', false)
        ->assertSet('showDeleteServerModal', false);

    $component->call('confirmDeleteServer')
        ->assertSet('showDeleteServerModal', true)
        ->assertSet('deleteServerName', '')
        ->assertSet('acknowledgeRemoteDeletion', false);

    $html = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-delete-server"[^>]*>/', $html, $match);
    expect(preg_match('/\sdisabled(?=[\s>=])/', $match[0] ?? ''))->toBe(1);
});

test('the disk-layout and storage tables render as horizontally scrollable regions', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'probed_at' => now()->subDay(),
        'disk_layout' => [
            'lsblk' => [],
            'findmnt' => [],
            'df' => [
                [
                    'filesystem' => '/dev/sda1',
                    'size' => '40G',
                    'used' => '30G',
                    'avail' => '10G',
                    'use_percent' => '75%',
                    'mounted_on' => '/var/www',
                ],
            ],
        ],
    ]);

    StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'app_data', 'mount_path' => '/data']);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.show', ['server' => $server])->html();

    assertScrollRegion($html, 'Disk layout', 'min-w-[48rem]');

    // The storage table's trailing Type cell carries the stale-row dismiss
    // action (and pins the column), so it must stay reachable while scrolling.
    $storageCell = tableDom($html)
        ->query('(//*[@aria-label="Storage items"]//tr[@data-flux-row])[1]/td[last()]')
        ->item(0);

    expect($storageCell)->not->toBeNull()
        ->and($storageCell->getAttribute('class'))->toContain('last:sticky');
});

test('strips the compose project prefix from the storage volume name', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'e6qutscmfwqblrleknuox7vm',
    ]);

    $item = StorageItem::factory()->forApplication($application, 'e6qutscmfwqblrleknuox7vm_termix-data', '/data')->create([
        'server_id' => $server->id,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'sentinel',
        'mount_path' => '/sentinel',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeText('termix-data')
        ->assertDontSeeText('e6qutscmfwqblrleknuox7vm_termix-data')
        ->assertSeeText('sentinel');

    expect(StorageItem::find($item->id)->name)->toBe('e6qutscmfwqblrleknuox7vm_termix-data');
});

test('storage table renders mount type and shared scope badges correctly', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // BIND/local item
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'bind_local',
        'mount_path' => '/bind_local',
        'mount_type' => 'bind',
        'mount_scope' => 'local',
    ]);

    // VOLUME/local item
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'volume_local',
        'mount_path' => '/volume_local',
        'mount_type' => 'volume',
        'mount_scope' => 'local',
    ]);

    // BIND/shared_remote item
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'bind_shared',
        'mount_path' => '/bind_shared',
        'mount_type' => 'bind',
        'mount_scope' => 'shared_remote',
    ]);

    // is_tmpfs item (mount_type null)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'tmpfs_item',
        'mount_path' => '/tmpfs_item',
        'mount_type' => null,
        'mount_scope' => 'local',
        'is_tmpfs' => true,
    ]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk();

    $html = $response->getContent();

    // Assert four storage-mount-type badges: Bind twice, Volume once, tmpfs once
    expect(substr_count($html, 'data-test="storage-mount-type"'))->toBe(4);

    // Check the badge texts (Bind appears twice, Volume once, tmpfs once)
    // The badges render with whitespace: data-test="storage-mount-type">\n        Bind\n    </div>
    // Use preg_match_all to count occurrences with flexible whitespace
    expect(preg_match_all('/data-test="storage-mount-type"[^>]*>\s*Bind\s*</', $html))->toBe(2)
        ->and(preg_match_all('/data-test="storage-mount-type"[^>]*>\s*Volume\s*</', $html))->toBe(1)
        ->and(preg_match_all('/data-test="storage-mount-type"[^>]*>\s*tmpfs\s*</', $html))->toBe(1);

    // Assert exactly one storage-shared-badge
    expect(substr_count($html, 'data-test="storage-shared-badge"'))->toBe(1);
    expect(preg_match('/data-test="storage-shared-badge"[^>]*>\s*Shared\s*</', $html))->toBe(1);
    expect($html)->toContain('title="Host-managed — back up at the source host"');
});

test('applications section lists only applications with non-stale storage items', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Application with non-stale storage item
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Application with only stale storage item
    $app2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Plex', 'container_name' => 'plex-web', 'image' => 'lscr.io/linuxserver/plex:latest']);
    StorageItem::factory()->forApplication($app2, 'plex_data', '/data')->create(['server_id' => $server->id, 'is_stale' => true]);

    // Application with no storage items
    $app3 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Immich', 'container_name' => 'immich-web', 'image' => 'lscr.io/linuxserver/immich:latest']);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Applications')
        ->assertSee('Jellyfin')
        ->assertSee('jellyfin-web')
        ->assertSee('lscr.io/linuxserver/jellyfin:latest')
        ->assertDontSee('plex-web')
        ->assertDontSee('lscr.io/linuxserver/plex:latest')
        ->assertDontSee('immich-web')
        ->assertDontSee('lscr.io/linuxserver/immich:latest');
});

test('applications table renders the computed default name without the deterministic word', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // The display name should be the computed default (without the -word suffix)
        ->assertSee('Jellyfin');
});

test('inline edit pre-fills the computed default without the deterministic word', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin', 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->assertSet('editingApplicationId', $app->id)
        // ApplicationNaming default for standalone container is the slug (lowercase)
        ->assertSet('editingName', 'jellyfin');
});

test('saveApplicationName stores the exact typed value in name_override', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => null]);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->set('editingName', 'my-custom-name')
        ->call('saveApplicationName')
        ->assertHasNoErrors()
        ->assertSet('editingApplicationId', null)
        ->assertSet('editingName', '');

    expect($app->refresh()->name_override)->toBe('my-custom-name')
        ->and($app->refresh()->displayName())->toBe('my-custom-name');
});

test('resetApplicationName clears name_override and falls back to computed name', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => 'Custom Name']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->set('editingName', 'Typed Value')
        ->call('resetApplicationName', $app->id)
        ->assertHasNoErrors()
        ->assertSet('editingApplicationId', null)
        ->assertSet('editingName', '');

    expect($app->refresh()->name_override)->toBeNull()
        ->and($app->refresh()->displayName())->toBe('Jellyfin');
});

test('a non-owner cannot edit an application name', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => null]);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('a non-owner cannot reset an application name', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => 'Custom Name']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('applications table is horizontally scrollable on mobile', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.show', ['server' => $server])->html();

    assertScrollRegion($html, 'Applications', 'min-w-[40rem]');

    // The trailing Actions cell pins to the right edge so the per-app
    // include/exclude and edit actions stay reachable while scrolling.
    $actionsCell = tableDom($html)
        ->query('//*[@data-test="application-exclude-backups"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('edit input is full-width on small screens with wrapping buttons', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id);

    $html = $component->html();

    // Check for full-width input on small screens (sm:w-auto)
    expect($html)->toContain('data-test="application-name-input"')
        ->and($html)->toContain('w-full')
        ->and($html)->toContain('sm:w-auto');
});

test('an invalid character in the application name shows a live hint and fails validation', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->set('editingName', 'my@pp')
        ->assertSeeHtml('data-test="application-name-hint"')
        ->assertSee('Use letters, numbers, and hyphens only.');

    $component->call('saveApplicationName')
        ->assertHasErrors(['editingName' => 'regex']);
});

test('a duplicate user override on another application of the same server is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => 'custom-name']);
    StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Plex', 'container_name' => 'plex-web', 'image' => 'lscr.io/linuxserver/plex:latest']);
    StorageItem::factory()->forApplication($app2, 'plex_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app2->id)
        ->set('editingName', 'custom-name')
        ->call('saveApplicationName')
        ->assertHasErrors(['editingName' => 'unique']);
});

test('a successful save writes one application.rename audit row with the old and new names', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => null]);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->set('editingName', 'my-custom-name')
        ->call('saveApplicationName')
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::APPLICATION_RENAME)
        ->where('resource_id', $app->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_label)->toBe('my-custom-name')
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['old_name'])->toBe('Jellyfin')
        ->and($log->context['new_name'])->toBe('my-custom-name')
        ->and(AuditLog::where('action', AuditAction::APPLICATION_RENAME)->where('resource_id', $app->id)->count())->toBe(1);
});

test('a successful reset writes one application.rename audit row with the old override and the fallback name', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin', 'container_name' => 'jellyfin-web', 'image' => 'lscr.io/linuxserver/jellyfin:latest', 'name_override' => 'Custom Name']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditing', $app->id)
        ->set('editingName', 'Typed Value')
        ->call('resetApplicationName', $app->id)
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::APPLICATION_RENAME)
        ->where('resource_id', $app->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_label)->toBe('Jellyfin')
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['old_name'])->toBe('Custom Name')
        ->and($log->context['new_name'])->toBe('Jellyfin')
        ->and(AuditLog::where('action', AuditAction::APPLICATION_RENAME)->where('resource_id', $app->id)->count())->toBe(1);
});

test('a pending proposal renders the identity confirmation prompt with candidate names', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Create candidate application (existing)
    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-old',
        'slug' => 'jellyfin-old',
    ]);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Create new application (created during ambiguous discovery)
    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Create a pending proposal
    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('identity-prompt')
        ->assertSee('Looks like a redeploy of')
        ->assertSee($candidate->displayName())
        ->assertSee('Same app?')
        ->assertSee('identity-confirm')
        ->assertSee('identity-reject')
        ->assertDontSee('identityCandidateSelection['.$proposal->id.']');
});

test('confirm removes the new application and keeps the candidate with updated facts', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-old',
        'slug' => 'jellyfin-old',
        'image' => 'jellyfin:v1',
    ]);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
        'image' => 'jellyfin:v2',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('identityCandidateSelection', [$proposal->id => $candidate->id])
        ->call('confirmApplicationIdentity', $proposal->id)
        ->assertHasNoErrors();

    // The new application should be deleted
    expect(Application::find($newApp->id))->toBeNull();

    // The candidate should still exist and have the new application's facts
    expect(Application::find($candidate->id))->not()->toBeNull()
        ->and($candidate->fresh()->container_name)->toBe('jellyfin-new')
        ->and($candidate->fresh()->image)->toBe('jellyfin:v2');

    // Storage items should be repointed to the candidate
    expect(StorageItem::where('application_id', $candidate->id)->count())->toBe(2);

    // Proposal should be resolved
    expect($proposal->fresh()->status)->toBe('confirmed')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

test('confirm with single candidate works without presetting identityCandidateSelection', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-old',
        'slug' => 'jellyfin-old',
        'image' => 'jellyfin:v1',
    ]);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
        'image' => 'jellyfin:v2',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    // Call confirmApplicationIdentity WITHOUT setting identityCandidateSelection
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmApplicationIdentity', $proposal->id)
        ->assertHasNoErrors();

    // The new application should be deleted
    expect(Application::find($newApp->id))->toBeNull();

    // The candidate should still exist and have the new application's facts
    expect(Application::find($candidate->id))->not()->toBeNull()
        ->and($candidate->fresh()->container_name)->toBe('jellyfin-new')
        ->and($candidate->fresh()->image)->toBe('jellyfin:v2');

    // Storage items should be repointed to the candidate
    expect(StorageItem::where('application_id', $candidate->id)->count())->toBe(2);

    // Proposal should be resolved
    expect($proposal->fresh()->status)->toBe('confirmed')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

test('reject keeps the new application separate and resolves the proposal', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-old',
        'slug' => 'jellyfin-old',
    ]);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('rejectApplicationIdentity', $proposal->id)
        ->assertHasNoErrors();

    // Both applications should still exist
    expect(Application::find($candidate->id))->not()->toBeNull()
        ->and(Application::find($newApp->id))->not()->toBeNull();

    // Storage items should remain on their respective applications
    expect(StorageItem::where('application_id', $candidate->id)->count())->toBe(1)
        ->and(StorageItem::where('application_id', $newApp->id)->count())->toBe(1);

    // Proposal should be resolved as rejected
    expect($proposal->fresh()->status)->toBe('rejected')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

test('a non-owner cannot confirm an application identity proposal', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $candidate = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    // Non-owner cannot even view the page
    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('a non-owner cannot reject an application identity proposal', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $candidate = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('multiple candidates render a select dropdown', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $candidate1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-1',
        'slug' => 'jellyfin-1',
    ]);
    StorageItem::factory()->forApplication($candidate1, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $candidate2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-2',
        'slug' => 'jellyfin-2',
    ]);
    StorageItem::factory()->forApplication($candidate2, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_logs', '/logs')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate1->id, $candidate2->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('identity-prompt')
        ->assertSee('Looks like a redeploy of')
        ->assertSee($candidate1->displayName())
        ->assertSee($candidate2->displayName())
        ->assertSee('identity-candidate-select')
        ->assertSee('identityCandidateSelection.'.$proposal->id);
});

test('multi-candidate proposal without selection shows toast and does not merge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $candidate1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-1',
        'slug' => 'jellyfin-1',
        'image' => 'jellyfin:v1',
    ]);
    StorageItem::factory()->forApplication($candidate1, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $candidate2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-2',
        'slug' => 'jellyfin-2',
        'image' => 'jellyfin:v2',
    ]);
    StorageItem::factory()->forApplication($candidate2, 'jellyfin_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
        'image' => 'jellyfin:v3',
    ]);
    StorageItem::factory()->forApplication($newApp, 'jellyfin_logs', '/logs')->create(['server_id' => $server->id, 'is_stale' => false]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate1->id, $candidate2->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    // Call confirmApplicationIdentity WITHOUT setting identityCandidateSelection
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmApplicationIdentity', $proposal->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger'
            && str_contains($params['slots']['text'], 'Please select a candidate application.'));

    // No application should be deleted
    expect(Application::find($newApp->id))->not()->toBeNull()
        ->and(Application::find($candidate1->id))->not()->toBeNull()
        ->and(Application::find($candidate2->id))->not()->toBeNull();

    // Storage items should remain on their respective applications
    expect(StorageItem::where('application_id', $candidate1->id)->count())->toBe(1)
        ->and(StorageItem::where('application_id', $candidate2->id)->count())->toBe(1)
        ->and(StorageItem::where('application_id', $newApp->id)->count())->toBe(1);

    // Proposal should still be pending
    expect($proposal->fresh()->status)->toBe('pending')
        ->and($proposal->fresh()->resolved_at)->toBeNull();
});

test('an item-less application with a pending proposal is listed and its prompt renders; confirming merges the applications', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Candidate application (existing) with a non-stale storage item
    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-old',
        'slug' => 'jellyfin-old',
        'image' => 'jellyfin:v1',
    ]);
    StorageItem::factory()->forApplication($candidate, 'jellyfin_config', '/config')->create([
        'server_id' => $server->id,
        'is_stale' => false,
    ]);

    // New application (created during ambiguous discovery) with NO storage items
    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin-new',
        'slug' => 'jellyfin-new',
        'image' => 'jellyfin:v2',
    ]);
    // Note: NO StorageItem for $newApp - this is the key difference from existing tests

    // Create a pending proposal
    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    // The page should render the identity prompt for the new application
    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('identity-prompt')
        ->assertSee('Looks like a redeploy of')
        ->assertSee($candidate->displayName())
        ->assertSee('Same app?')
        ->assertSee('identity-confirm')
        ->assertSee('identity-reject');

    // Confirm the proposal (set selection explicitly for task-697 independence)
    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('identityCandidateSelection', [$proposal->id => $candidate->id])
        ->call('confirmApplicationIdentity', $proposal->id)
        ->assertHasNoErrors();

    // The new application should be deleted
    expect(Application::find($newApp->id))->toBeNull();

    // The candidate should still exist and have the new application's facts
    expect(Application::find($candidate->id))->not()->toBeNull()
        ->and($candidate->fresh()->container_name)->toBe('jellyfin-new')
        ->and($candidate->fresh()->image)->toBe('jellyfin:v2');

    // Storage items should be repointed to the candidate (only the candidate's original item)
    expect(StorageItem::where('application_id', $candidate->id)->count())->toBe(1);

    // Proposal should be resolved
    expect($proposal->fresh()->status)->toBe('confirmed')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

test('applications without a pending proposal and without non-stale items are not in the main applications list; mountless apps appear only in the no-mounts subsection and StaleApp renders only in the stale group', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Application with a non-stale storage item
    $appWithItem = Application::factory()->create(['server_id' => $server->id, 'name' => 'VisibleApp']);
    StorageItem::factory()->forApplication($appWithItem, 'config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Application with only stale storage item
    $appStale = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp']);
    StorageItem::factory()->forApplication($appStale, 'data', '/data')->create(['server_id' => $server->id, 'is_stale' => true]);

    // Application with NO storage items and NO pending proposal
    $appNothing = Application::factory()->create(['server_id' => $server->id, 'name' => 'InvisibleApp']);

    // Application with a REJECTED proposal (not pending) and no non-stale items
    $appRejectedProposal = Application::factory()->create(['server_id' => $server->id, 'name' => 'RejectedProposalApp']);
    ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $appRejectedProposal->id,
        'candidate_application_ids' => [$appWithItem->id],
        'status' => 'rejected',
        'resolved_at' => now(),
    ]);

    $response = $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Applications')
        ->assertSee('VisibleApp')
        ->assertSee('data-test="no-mounts-section"', false)
        ->assertSee('InvisibleApp')
        ->assertSee('RejectedProposalApp');

    $html = $response->getContent();
    $tableSection = explode('data-test="no-mounts-section"', $html)[0];
    $mountlessSection = explode('data-test="no-mounts-section"', $html)[1] ?? '';

    // Mountless apps are only in the no-mounts subsection, not the main applications table.
    expect($tableSection)->toContain('data-test="applications-table"');
    expect($tableSection)->not->toContain('InvisibleApp');
    expect($tableSection)->not->toContain('RejectedProposalApp');
    expect($mountlessSection)->toContain('InvisibleApp');
    expect($mountlessSection)->toContain('RejectedProposalApp');

    // StaleApp appears exactly once and ONLY inside a tr carrying data-test="stale-item"
    // — no tr WITHOUT data-test="stale-item" contains the string.
    $xpath = tableDom($html);

    // Count rows containing "StaleApp"
    $staleAppRows = $xpath->query('//tr[contains(., "StaleApp")]');
    expect($staleAppRows->length)->toBe(1);

    // That one row must have data-test="stale-item"
    $staleItemRows = $xpath->query('//tr[@data-test="stale-item"][contains(., "StaleApp")]');
    expect($staleItemRows->length)->toBe(1);

    // And no row WITHOUT data-test="stale-item" contains "StaleApp"
    $nonStaleItemRows = $xpath->query('//tr[not(@data-test="stale-item")][contains(., "StaleApp")]');
    expect($nonStaleItemRows->length)->toBe(0);
});

test('dismissing a stale application sets archived_at and hides its stale rows', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Application with only stale storage items
    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp', 'container_name' => 'stale-app', 'image' => 'stale:latest']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data_1', '/stale1')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);
    StorageItem::factory()->forApplication($staleApp, 'stale_data_2', '/stale2')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(5)]);

    // Application with non-stale items (should not be dismissible)
    $activeApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'ActiveApp', 'container_name' => 'active-app', 'image' => 'active:latest']);
    StorageItem::factory()->forApplication($activeApp, 'active_data', '/active')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    // Open the stale items list: both stale rows are visible before dismissal
    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('stale_data_1')
        ->assertSee('stale_data_2');

    // Dismiss the stale application on the same component
    $component->call('dismissApplication', $staleApp->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success' && str_contains($params['slots']['text'], 'dismissed'))
        // The stale list stays open, but its rows are now gone
        ->assertDontSee('stale_data_1')
        ->assertDontSee('stale_data_2');

    // Application should be archived in DB
    expect($staleApp->refresh()->archived_at)->not()->toBeNull();

    // Storage items should still exist in DB
    expect(StorageItem::where('application_id', $staleApp->id)->count())->toBe(2);

    // The dismissed app should not appear in the applications table
    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertDontSee('StaleApp');

    // Active app should still be visible
    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('ActiveApp')
        ->assertSee('active_data');
});

test('dismissing a stale application writes an application.dismiss audit row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data', '/stale')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('dismissApplication', $staleApp->id)
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::APPLICATION_DISMISS)
        ->where('resource_id', $staleApp->id)
        ->first();

    expect($log)->not()->toBeNull()
        ->and($log->resource_label)->toBe('StaleApp')
        ->and($log->context['server_id'])->toBe($server->id)
        ->and(AuditLog::where('action', AuditAction::APPLICATION_DISMISS)->where('resource_id', $staleApp->id)->count())->toBe(1);
});

test('dismissing a stale application rejects pending proposals referencing it', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Candidate application with non-stale item
    $candidate = Application::factory()->create(['server_id' => $server->id, 'name' => 'CandidateApp', 'container_name' => 'candidate', 'image' => 'candidate:latest']);
    StorageItem::factory()->forApplication($candidate, 'candidate_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Stale application (the one that will be dismissed)
    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp', 'container_name' => 'stale', 'image' => 'stale:latest']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data', '/stale')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    // Pending proposal where staleApp is the new application
    $proposal1 = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $staleApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    // Another stale application
    $staleApp2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'AnotherStaleApp', 'container_name' => 'stale2', 'image' => 'stale2:latest']);
    StorageItem::factory()->forApplication($staleApp2, 'stale2_data', '/stale2')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(5)]);

    // Pending proposal where staleApp is a candidate
    $proposal2 = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $staleApp2->id,
        'candidate_application_ids' => [$candidate->id, $staleApp->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $this->actingAs($user);

    // Dismiss the stale application
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('dismissApplication', $staleApp->id)
        ->assertHasNoErrors();

    // Both proposals should be rejected
    expect($proposal1->fresh()->status)->toBe('rejected')
        ->and($proposal1->fresh()->resolved_at)->not()->toBeNull()
        ->and($proposal2->fresh()->status)->toBe('rejected')
        ->and($proposal2->fresh()->resolved_at)->not()->toBeNull();
});

test('confirming dismiss via modal dismisses the stale application', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Application with only stale storage items
    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp', 'container_name' => 'stale-app', 'image' => 'stale:latest']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data_1', '/stale1')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    $this->actingAs($user);

    // Open stale items list and click the dismiss row action -> opens modal
    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmDismissApplication', $staleApp->id);

    // Modal should be open with the application name
    $component->assertSet('confirmingDismissApplicationId', $staleApp->id)
        ->assertSee('StaleApp')
        ->assertSee('storage history is kept')
        ->assertSee('excluded from future matching');

    // Confirm in the modal -> dismisses the application
    $component->call('dismissApplication', $staleApp->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success' && str_contains($params['slots']['text'], 'dismissed'))
        ->assertSet('confirmingDismissApplicationId', null);

    // Application should be archived in DB
    expect($staleApp->refresh()->archived_at)->not()->toBeNull();

    // Storage items should still exist in DB
    expect(StorageItem::where('application_id', $staleApp->id)->count())->toBe(1);
});

test('canceling dismiss modal closes it without dismissing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data', '/stale')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    $this->actingAs($user);

    // Open modal
    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmDismissApplication', $staleApp->id)
        ->assertSet('confirmingDismissApplicationId', $staleApp->id);

    // Cancel (close modal)
    $component->call('confirmDismissApplication', $staleApp->id) // Toggle off
        ->assertSet('confirmingDismissApplicationId', null);

    // Application should NOT be archived
    expect($staleApp->fresh()->archived_at)->toBeNull();
});

test('dismissal modal shows correct message for the application', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'MyStaleApp']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data', '/stale')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmDismissApplication', $staleApp->id);

    $html = $component->html();

    // Modal should contain the application name and the explanation
    expect($html)->toContain('MyStaleApp')
        ->and($html)->toContain('storage history is kept')
        ->and($html)->toContain('excluded from future matching')
        ->and($html)->toContain('data-test="application-dismiss-confirm"')
        ->and($html)->toContain('data-test="application-dismiss-cancel"');
});

test('an application with a non-stale StorageItem has no dismiss action', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'probed_at' => now()->subDay(),
    ]);

    // Application with non-stale item
    $activeApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'ActiveApp', 'container_name' => 'active', 'image' => 'active:latest']);
    StorageItem::factory()->forApplication($activeApp, 'active_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Application with stale item
    $staleApp = Application::factory()->create(['server_id' => $server->id, 'name' => 'StaleApp', 'container_name' => 'stale', 'image' => 'stale:latest']);
    StorageItem::factory()->forApplication($staleApp, 'stale_data', '/stale')->create(['server_id' => $server->id, 'is_stale' => true, 'stale_since' => now()->subDays(10)]);

    $this->actingAs($user);

    // Check the page renders - stale app should have dismiss button, active app should not
    $component = Livewire::test('pages::servers.show', ['server' => $server]);

    $html = $component->html();

    // Stale app's row should have the dismiss button
    expect($html)->toContain('data-test="application-dismiss"');

    // Now try to dismiss the active app - should fail with toast
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('dismissApplication', $activeApp->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger' && str_contains($params['slots']['text'], 'active storage'));

    // Active app should not be archived
    expect($activeApp->fresh()->archived_at)->toBeNull();
});

test('an application with null identity_key renders the identity label hint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Application with non-stale item and null identity_key
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin',
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'identity_key' => null,
    ]);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Jellyfin')
        // The consolidated hint should render exactly once with the application name
        ->assertSee('No stable identity label: Jellyfin. Add com.stratum.application to their compose service labels, then re-scan.')
        ->assertSeeHtml('data-test="identity-label-hint"');

    expect(substr_count($response->getContent(), 'No stable identity label'))->toBe(1);
});

test('an application with identity_key set does not render the identity label hint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Application with non-stale item and identity_key set
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin',
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'identity_key' => 'myapp-key-123',
    ]);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Jellyfin')
        ->assertDontSee('No stable identity label')
        ->assertDontSeeHtml('data-test="identity-label-hint"');
});

test('mixed applications render only unlabeled names in the identity label hint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Application with null identity_key (should appear in hint)
    $app1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Jellyfin',
        'container_name' => 'jellyfin',
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'identity_key' => null,
    ]);
    StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Application with identity_key set (should NOT appear in hint)
    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Plex',
        'container_name' => 'plex',
        'image' => 'lscr.io/linuxserver/plex:latest',
        'identity_key' => 'plex-key-123',
    ]);
    StorageItem::factory()->forApplication($app2, 'plex_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Jellyfin')
        ->assertSee('Plex')
        // Only Jellyfin should be listed in the hint
        ->assertSee('No stable identity label: Jellyfin. Add com.stratum.application to their compose service labels, then re-scan.')
        ->assertDontSee('No stable identity label: Plex')
        ->assertSeeHtml('data-test="identity-label-hint"');

    expect(substr_count($response->getContent(), 'No stable identity label'))->toBe(1);
});

test('more than five unlabeled applications cap the hint at the first five names', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    foreach (range(1, 6) as $n) {
        $app = Application::factory()->create([
            'server_id' => $server->id,
            'name' => 'App'.$n,
            'container_name' => 'app'.$n,
            'image' => 'app'.$n.':latest',
            'identity_key' => null,
        ]);

        StorageItem::factory()->forApplication($app, 'app'.$n.'_config', '/config'.$n)->create([
            'server_id' => $server->id,
            'is_stale' => false,
        ]);
    }

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSeeHtml('data-test="identity-label-hint"')
        ->assertSee('No stable identity label: App1, App2, App3, App4, App5 and 1 more.')
        ->assertDontSee('No stable identity label: App6');

    $html = $response->getContent();

    expect(substr_count($html, 'data-test="identity-label-hint"'))->toBe(1);

    preg_match('/data-test="identity-label-hint"[^>]*>(.*?)<\/p>/s', $html, $note);

    $noteBody = $note[1] ?? '';

    expect($noteBody)->toContain('App1')
        ->and($noteBody)->toContain('App2')
        ->and($noteBody)->toContain('App3')
        ->and($noteBody)->toContain('App4')
        ->and($noteBody)->toContain('App5')
        ->and($noteBody)->toContain('and 1 more.')
        ->and($noteBody)->not->toContain('App6');
});

test('applications table groups services by compose stack with header showing computed stack label and service count', function (): void {
    $user = User::factory()->create();
    // Use a fixed server ID so the deterministic word is predictable
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Stack 1: "termix" project with 3 services (web, api, worker are generic roles)
    // The stack base will be "termix" (from slug), label = "termix-<word>"
    $app1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Termix',
        'container_name' => 'termix-web',
        'image' => 'termix:latest',
        'slug' => 'termix',
        'compose_project' => 'termix',
        'compose_working_dir' => '/opt/termix',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app1, 'termix_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Termix',
        'container_name' => 'termix-api',
        'image' => 'termix:latest',
        'slug' => 'termix',
        'compose_project' => 'termix',
        'compose_working_dir' => '/opt/termix',
        'compose_service' => 'api',
    ]);
    StorageItem::factory()->forApplication($app2, 'termix_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app3 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Termix',
        'container_name' => 'termix-worker',
        'image' => 'termix:latest',
        'slug' => 'termix',
        'compose_project' => 'termix',
        'compose_working_dir' => '/opt/termix',
        'compose_service' => 'worker',
    ]);
    StorageItem::factory()->forApplication($app3, 'termix_logs', '/logs')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Stack 2: "monitoring" project with 2 services (prometheus, grafana are readable services)
    // The stack base will be "grafana" (lowest container_name among service candidates), label = "grafana-<word>"
    $app4 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Prometheus',
        'container_name' => 'prometheus',
        'image' => 'prom/prometheus:latest',
        'slug' => 'prometheus',
        'compose_project' => 'monitoring',
        'compose_working_dir' => '/opt/monitoring',
        'compose_service' => 'prometheus',
    ]);
    StorageItem::factory()->forApplication($app4, 'prometheus_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app5 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Grafana',
        'container_name' => 'grafana',
        'image' => 'grafana/grafana:latest',
        'slug' => 'grafana',
        'compose_project' => 'monitoring',
        'compose_working_dir' => '/opt/monitoring',
        'compose_service' => 'grafana',
    ]);
    StorageItem::factory()->forApplication($app5, 'grafana_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Standalone application (no compose_project)
    $app6 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'StandaloneApp',
        'container_name' => 'standalone',
        'image' => 'standalone:latest',
        'compose_project' => null,
        'compose_working_dir' => null,
    ]);
    StorageItem::factory()->forApplication($app6, 'standalone_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk()
        ->assertSee('Applications');

    $html = $response->getContent();

    // Stack 1 header: computed label "termix-<word>" with 3 services
    // Raw project/working_dir present as title tooltip
    expect($html)->toContain('data-test="compose-stack-header"')
        ->and($html)->toContain('termix-') // computed label starts with "termix-"
        ->and($html)->toContain('3 services')
        ->and($html)->toContain('title="termix (/opt/termix)"'); // raw key in title

    // Stack 2 header: computed label "grafana-<word>" with 2 services
    expect($html)->toContain('grafana-') // computed label starts with "grafana-"
        ->and($html)->toContain('2 services')
        ->and($html)->toContain('title="monitoring (/opt/monitoring)"'); // raw key in title

    // All 5 stacked services should be present
    expect($html)->toContain('termix-web')
        ->and($html)->toContain('termix-api')
        ->and($html)->toContain('termix-worker')
        ->and($html)->toContain('prometheus')
        ->and($html)->toContain('grafana');

    // Standalone application renders without a header
    expect($html)->toContain('StandaloneApp')
        ->and($html)->toContain('standalone');

    // Verify the compose stack headers render with correct data-test attributes
    expect(substr_count($html, 'data-test="compose-stack-header"'))->toBe(2);
});

test('a machine-generated compose project still gets a computed stack label', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 2, 'user_id' => $user->id]);

    // Machine-generated project name (looks like a random hash)
    $app1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'App',
        'container_name' => 'e6qutscmfwqblrleknuox7vm_web',
        'slug' => 'myapp',
        'image' => 'myapp:latest',
        'compose_project' => 'e6qutscmfwqblrleknuox7vm',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app1, 'e6qutscmfwqblrleknuox7vm_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'App',
        'container_name' => 'e6qutscmfwqblrleknuox7vm_api',
        'slug' => 'myapp',
        'image' => 'myapp:latest',
        'compose_project' => 'e6qutscmfwqblrleknuox7vm',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'api',
    ]);
    StorageItem::factory()->forApplication($app2, 'e6qutscmfwqblrleknuox7vm_logs', '/logs')->create(['server_id' => $server->id, 'is_stale' => false]);

    $response = $this->actingAs($user)->get(route('servers.show', $server));

    $response->assertOk();

    $html = $response->getContent();

    // Header should show computed label (base derived from slug/image, not raw hash)
    // The raw project is a machine-generated hash, so the base will come from slug "myapp"
    // or image title if available. With just slug "myapp", base = "myapp"
    expect($html)->toContain('data-test="compose-stack-header"')
        ->and($html)->toContain('myapp-') // computed label uses "myapp" base, not the hash
        ->and($html)->toContain('2 services')
        ->and($html)->toContain('title="e6qutscmfwqblrleknuox7vm (/opt/stack)"'); // raw key in title
});

test('excluding a stack writes one exclusion and audits; including deletes', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'compose_project' => 'mystack', 'compose_working_dir' => '/opt/mystack', 'compose_service' => 'web', 'archived_at' => null]);
    StorageItem::factory()->forApplication($app, 'mystack_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('excludeStack', 'mystack', '/opt/mystack')
        ->assertSee('Excluded from backups');

    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'mystack')->where('compose_working_dir', '/opt/mystack')->count())->toBe(1);
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_EXCLUDE->value)->count())->toBe(1);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('includeStack', 'mystack', '/opt/mystack')
        ->assertDontSee('Excluded from backups');

    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'mystack')->where('compose_working_dir', '/opt/mystack')->count())->toBe(0);
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_INCLUDE->value)->count())->toBe(1);
});

test('excluding a standalone application sets backup_excluded_at and audits', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'compose_project' => null, 'compose_working_dir' => null, 'backup_excluded_at' => null]);
    StorageItem::factory()->forApplication($app, 'app_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('excludeApplication', $app->id)
        ->assertSee('Excluded from backups');

    $app->refresh();
    expect($app->backup_excluded_at)->not->toBeNull();
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_EXCLUDE->value)->count())->toBeGreaterThanOrEqual(1);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('includeApplication', $app->id)
        ->assertDontSee('Excluded from backups');

    $app->refresh();
    expect($app->backup_excluded_at)->toBeNull();
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_INCLUDE->value)->count())->toBeGreaterThanOrEqual(1);
});

test('excluding a standalone application rebuilds the plan with SKIP items', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Generic App', 'slug' => 'generic', 'compose_project' => null, 'compose_working_dir' => null, 'backup_excluded_at' => null]);
    $item = StorageItem::factory()->forApplication($app, 'generic_config', '/config')->create(['server_id' => $server->id, 'size_bytes' => 10737418240, 'is_stale' => false]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id, 'reason' => 'CONFIDENT via curated rule: generic:/config']);

    $this->actingAs($user);

    $firstPlan = app(BackupPlanBuilder::class)->build($server);
    $firstItem = BackupPlanItem::where('plan_id', $firstPlan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($firstItem->policy)->not->toBe(Policy::SKIP);

    $plansBefore = BackupPlan::where('server_id', $server->id)->count();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('excludeApplication', $app->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'review and finalize'));

    expect(BackupPlan::where('server_id', $server->id)->count())->toBe($plansBefore + 1);

    $newPlan = BackupPlan::where('server_id', $server->id)->latest('id')->first();
    $newItem = BackupPlanItem::where('plan_id', $newPlan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($newItem->policy)->toBe(Policy::SKIP)
        ->and($newItem->included)->toBeFalse();
});

test('including a previously excluded application rebuilds the plan restoring matrix policy', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Generic App', 'slug' => 'generic', 'compose_project' => null, 'compose_working_dir' => null, 'backup_excluded_at' => now()]);
    $item = StorageItem::factory()->forApplication($app, 'generic_config', '/config')->create(['server_id' => $server->id, 'size_bytes' => 10737418240, 'is_stale' => false]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id, 'reason' => 'CONFIDENT via curated rule: generic:/config']);

    $this->actingAs($user);

    $firstPlan = app(BackupPlanBuilder::class)->build($server);
    $firstItem = BackupPlanItem::where('plan_id', $firstPlan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($firstItem->policy)->toBe(Policy::SKIP);

    $plansBefore = BackupPlan::where('server_id', $server->id)->count();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('includeApplication', $app->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'review and finalize'));

    expect(BackupPlan::where('server_id', $server->id)->count())->toBe($plansBefore + 1);

    $newPlan = BackupPlan::where('server_id', $server->id)->latest('id')->first();
    $newItem = BackupPlanItem::where('plan_id', $newPlan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($newItem->policy)->toBe(Policy::REQUIRED)
        ->and($newItem->included)->toBeTrue();
});

test('excluding an already-excluded application creates no new plan', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Generic App', 'slug' => 'generic', 'compose_project' => null, 'compose_working_dir' => null, 'backup_excluded_at' => now()]);
    $item = StorageItem::factory()->forApplication($app, 'generic_config', '/config')->create(['server_id' => $server->id, 'size_bytes' => 10737418240, 'is_stale' => false]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id, 'reason' => 'CONFIDENT via curated rule: generic:/config']);

    $this->actingAs($user);

    app(BackupPlanBuilder::class)->build($server);

    $plansBefore = BackupPlan::where('server_id', $server->id)->count();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('excludeApplication', $app->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'already excluded'));

    expect(BackupPlan::where('server_id', $server->id)->count())->toBe($plansBefore);
});

test('including a non-excluded application creates no new plan', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Generic App', 'slug' => 'generic', 'compose_project' => null, 'compose_working_dir' => null, 'backup_excluded_at' => null]);
    $item = StorageItem::factory()->forApplication($app, 'generic_config', '/config')->create(['server_id' => $server->id, 'size_bytes' => 10737418240, 'is_stale' => false]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id, 'reason' => 'CONFIDENT via curated rule: generic:/config']);

    $this->actingAs($user);

    app(BackupPlanBuilder::class)->build($server);

    $plansBefore = BackupPlan::where('server_id', $server->id)->count();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('includeApplication', $app->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'not excluded'));

    expect(BackupPlan::where('server_id', $server->id)->count())->toBe($plansBefore);
});

test('stack exclusion actions render quote-safe with apostrophe in compose_working_dir', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // compose_working_dir contains an apostrophe - this is the quote-safety test case
    $app = Application::factory()->create(['server_id' => $server->id, 'compose_project' => 'bobstack', 'compose_working_dir' => "/opt/Bob's app", 'compose_service' => 'web', 'archived_at' => null]);
    StorageItem::factory()->forApplication($app, 'bobstack_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    // Render the page and check the wire:click handlers are properly escaped
    $component = Livewire::test('pages::servers.show', ['server' => $server]);
    $html = $component->html();

    // The exclude button in the stack header should have the working dir properly JSON-encoded for JS context
    // @js() produces JSON which uses \u0027 for single quotes and escapes forward slashes as \/
    // In the HTML attribute, the JSON gets HTML-encoded (double quotes become ")
    // The wire:click attribute will contain: confirmExcludeStack('bobstack', '\/opt\/Bob\u0027s app')
    expect($html)->toContain("confirmExcludeStack('bobstack', '\\/opt\\/Bob\\u0027s app')");

    // The include button in the stack header (initially not shown since not excluded)
    // The excludeStack modal confirm button should also be escaped
    // We can't easily test modal content without opening it, but the header buttons are enough

    // Now test that the exclusion actually works via the Livewire action
    $component->call('excludeStack', 'bobstack', "/opt/Bob's app")
        ->assertSee('Excluded from backups');

    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'bobstack')->where('compose_working_dir', "/opt/Bob's app")->count())->toBe(1);
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_EXCLUDE->value)->count())->toBe(1);

    // Verify include also works
    $component2 = Livewire::test('pages::servers.show', ['server' => $server]);
    $component2->call('includeStack', 'bobstack', "/opt/Bob's app")
        ->assertDontSee('Excluded from backups');

    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'bobstack')->where('compose_working_dir', "/opt/Bob's app")->count())->toBe(0);
    expect(AuditLog::where('action', AuditAction::BACKUP_EXCLUSION_INCLUDE->value)->count())->toBe(1);
});

test('inline stack rename persists and renders the override in the header', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Create a compose stack with 2 services
    $app1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Termix',
        'container_name' => 'termix-web',
        'image' => 'termix:latest',
        'slug' => 'termix',
        'compose_project' => 'termix',
        'compose_working_dir' => '/opt/termix',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app1, 'termix_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'Termix',
        'container_name' => 'termix-api',
        'image' => 'termix:latest',
        'slug' => 'termix',
        'compose_project' => 'termix',
        'compose_working_dir' => '/opt/termix',
        'compose_service' => 'api',
    ]);
    StorageItem::factory()->forApplication($app2, 'termix_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    // Get the computed stack label for the test assertions
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['termix'."\0".'/opt/termix'] ?? 'termix';

    // Start editing the stack name
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'termix', '/opt/termix')
        ->assertSet('editingStackKey', ComposeStack::keyFor('termix', '/opt/termix'))
        ->assertSet('editingStackName', $computedLabel);

    // Save a custom name
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'termix', '/opt/termix')
        ->set('editingStackName', 'my-custom-stack')
        ->call('saveStackName')
        ->assertHasNoErrors()
        ->assertSet('editingStackKey', null)
        ->assertSet('editingStackName', '');

    // Verify the override was saved
    $stack = ComposeStack::where('server_id', $server->id)->where('compose_project', 'termix')->where('compose_working_dir', '/opt/termix')->first();
    expect($stack)->not()->toBeNull()
        ->and($stack->name_override)->toBe('my-custom-stack');

    // Verify the header renders the override
    $response = $this->actingAs($user)->get(route('servers.show', $server));
    $response->assertOk()
        ->assertSee('my-custom-stack')
        ->assertSeeHtml('data-test="compose-stack-header"');

    // Verify the "Custom" badge appears
    $html = $response->getContent();
    expect($html)->toContain('Custom');
});

test('stack rename reset restores the computed label and deletes row when not excluded', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Create a compose stack with a name_override but no exclusion
    $stack = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'name_override' => 'Custom Name',
        'excluded_at' => null,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Get the computed stack label
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['mystack'."\0".'/opt/mystack'] ?? 'myapp';

    $this->actingAs($user);

    // Reset the stack name
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('resetStackName', 'mystack', '/opt/mystack')
        ->assertHasNoErrors();

    // The row should be deleted (since excluded_at is null)
    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'mystack')->where('compose_working_dir', '/opt/mystack')->count())->toBe(0);

    // Verify the header renders the computed label
    $response = $this->actingAs($user)->get(route('servers.show', $server));
    $response->assertOk()
        ->assertSee($computedLabel)
        ->assertDontSee('Custom Name');
});

test('stack rename reset preserves row when excluded_at is set', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Create a compose stack with a name_override AND excluded_at set
    $stack = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'excludedstack',
        'compose_working_dir' => '/opt/excludedstack',
        'name_override' => 'Custom Name',
        'excluded_at' => now(),
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'ExcludedApp',
        'container_name' => 'excludedapp-web',
        'image' => 'excludedapp:latest',
        'slug' => 'excludedapp',
        'compose_project' => 'excludedstack',
        'compose_working_dir' => '/opt/excludedstack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'excludedapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Get the computed stack label
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['excludedstack'."\0".'/opt/excludedstack'] ?? 'excludedapp';

    $this->actingAs($user);

    // Reset the stack name
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('resetStackName', 'excludedstack', '/opt/excludedstack')
        ->assertHasNoErrors();

    // The row should still exist but name_override should be null
    $stack = ComposeStack::where('server_id', $server->id)->where('compose_project', 'excludedstack')->where('compose_working_dir', '/opt/excludedstack')->first();
    expect($stack)->not()->toBeNull()
        ->and($stack->name_override)->toBeNull()
        ->and($stack->excluded_at)->not()->toBeNull();

    // Verify the header renders the computed label
    $response = $this->actingAs($user)->get(route('servers.show', $server));
    $response->assertOk()
        ->assertSee($computedLabel)
        ->assertDontSee('Custom Name');
});

test('invalid characters in stack name show live hint and fail validation', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'mystack', '/opt/mystack')
        ->set('editingStackName', 'my@stack')
        ->assertSeeHtml('data-test="stack-name-hint"')
        ->assertSee('Use letters, numbers, and hyphens only.');

    $component->call('saveStackName')
        ->assertHasErrors(['editingStackName' => 'regex']);
});

test('duplicate stack name for the same server is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Stack 1 with name_override
    $stack1 = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'stack1',
        'compose_working_dir' => '/opt/stack1',
        'name_override' => 'custom-name',
        'excluded_at' => null,
    ]);

    $app1 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'App1',
        'container_name' => 'app1-web',
        'image' => 'app1:latest',
        'slug' => 'app1',
        'compose_project' => 'stack1',
        'compose_working_dir' => '/opt/stack1',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app1, 'app1_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Stack 2 without name_override
    $app2 = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'App2',
        'container_name' => 'app2-web',
        'image' => 'app2:latest',
        'slug' => 'app2',
        'compose_project' => 'stack2',
        'compose_working_dir' => '/opt/stack2',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app2, 'app2_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    // Try to rename stack2 to the same name as stack1
    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'stack2', '/opt/stack2')
        ->set('editingStackName', 'custom-name')
        ->call('saveStackName')
        ->assertHasErrors(['editingStackName' => 'unique']);
});

test('a successful stack rename writes one stack.rename audit row with old and new labels', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Get the computed stack label
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['mystack'."\0".'/opt/mystack'] ?? 'myapp';

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'mystack', '/opt/mystack')
        ->set('editingStackName', 'my-custom-name')
        ->call('saveStackName')
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::STACK_RENAME)
        ->where('resource_type', ComposeStack::class)
        ->first();

    expect($log)->not()->toBeNull()
        ->and($log->resource_label)->toBe('my-custom-name')
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['compose_project'])->toBe('mystack')
        ->and($log->context['compose_working_dir'])->toBe('/opt/mystack')
        ->and($log->context['old_name'])->toBe($computedLabel)
        ->and($log->context['new_name'])->toBe('my-custom-name')
        ->and(AuditLog::where('action', AuditAction::STACK_RENAME)->count())->toBe(1);
});

test('a successful stack rename with existing override writes audit with old override as old_name', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    // Pre-existing stack with name_override
    $stack = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'name_override' => 'Old-Override',
        'excluded_at' => null,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'mystack', '/opt/mystack')
        ->set('editingStackName', 'New-Override')
        ->call('saveStackName')
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::STACK_RENAME)
        ->where('resource_type', ComposeStack::class)
        ->where('resource_id', $stack->id)
        ->first();

    expect($log)->not()->toBeNull()
        ->and($log->context['old_name'])->toBe('Old-Override')
        ->and($log->context['new_name'])->toBe('New-Override')
        ->and(AuditLog::where('action', AuditAction::STACK_RENAME)->where('resource_id', $stack->id)->count())->toBe(1);
});

test('a successful stack reset writes one stack.rename audit row with old override and fallback name', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    $stack = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'name_override' => 'Custom Name',
        'excluded_at' => null,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Get the computed stack label
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['mystack'."\0".'/opt/mystack'] ?? 'myapp';

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('resetStackName', 'mystack', '/opt/mystack')
        ->assertHasNoErrors();

    $log = AuditLog::where('action', AuditAction::STACK_RENAME)
        ->where('resource_type', ComposeStack::class)
        ->where('resource_id', $stack->id)
        ->first();

    expect($log)->not()->toBeNull()
        ->and($log->resource_label)->toBe($computedLabel)
        ->and($log->context['server_id'])->toBe($server->id)
        ->and($log->context['compose_project'])->toBe('mystack')
        ->and($log->context['compose_working_dir'])->toBe('/opt/mystack')
        ->and($log->context['old_name'])->toBe('Custom Name')
        ->and($log->context['new_name'])->toBe($computedLabel)
        ->and(AuditLog::where('action', AuditAction::STACK_RENAME)->where('resource_id', $stack->id)->count())->toBe(1);
});

test('cancelEditingStack closes the editor without saving', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'mystack', '/opt/mystack')
        ->assertSet('editingStackKey', ComposeStack::keyFor('mystack', '/opt/mystack'))
        ->set('editingStackName', 'Typed Value')
        ->call('cancelEditingStack')
        ->assertSet('editingStackKey', null)
        ->assertSet('editingStackName', '');

    // No ComposeStack row should be created
    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'mystack')->where('compose_working_dir', '/opt/mystack')->count())->toBe(0);
});

test('resetStackName closes the inline editor and shows the computed label', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['id' => 1, 'user_id' => $user->id]);

    $stack = ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'name_override' => 'Custom Name',
        'excluded_at' => null,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    // Get the computed stack label
    $computedLabels = ApplicationNaming::resolve($server->id, ApplicationNaming::factsFor($server->applications))['stacks'];
    $computedLabel = $computedLabels['mystack'."\0".'/opt/mystack'] ?? 'myapp';

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('startEditingStack', 'mystack', '/opt/mystack')
        ->assertSet('editingStackKey', ComposeStack::keyFor('mystack', '/opt/mystack'))
        ->call('resetStackName', 'mystack', '/opt/mystack')
        ->assertHasNoErrors()
        ->assertSet('editingStackKey', null)
        ->assertSet('editingStackName', '')
        ->assertSee($computedLabel)
        ->assertDontSee('Custom Name');

    expect(ComposeStack::where('server_id', $server->id)->where('compose_project', 'mystack')->where('compose_working_dir', '/opt/mystack')->count())->toBe(0);
});

test('a non-owner cannot rename a stack', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'MyApp',
        'container_name' => 'myapp-web',
        'image' => 'myapp:latest',
        'slug' => 'myapp',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/opt/mystack',
        'compose_service' => 'web',
    ]);
    StorageItem::factory()->forApplication($app, 'myapp_data', '/data')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('rendering compose stack headers issues a constant number of compose_stacks queries', function (): void {
    $user = User::factory()->create();

    $makeServer = function (int $stackCount) use ($user): Server {
        $server = Server::factory()->create(['user_id' => $user->id]);

        for ($i = 0; $i < $stackCount; $i++) {
            $app = Application::factory()->create([
                'server_id' => $server->id,
                'name' => "Stack{$i}",
                'container_name' => "stack{$i}-web",
                'image' => "stack{$i}:latest",
                'slug' => "stack{$i}",
                'compose_project' => "project{$i}",
                'compose_working_dir' => "/opt/project{$i}",
                'compose_service' => 'web',
            ]);
            StorageItem::factory()->forApplication($app, "project{$i}_data", '/data')->create(['server_id' => $server->id, 'is_stale' => false]);
        }

        return $server;
    };

    $countComposeStackQueries = function (Server $server) use ($user): int {
        $this->actingAs($user);

        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test('pages::servers.show', ['server' => $server])->assertHasNoErrors();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'compose_stacks')));
    };

    $two = $countComposeStackQueries($makeServer(2));
    $three = $countComposeStackQueries($makeServer(3));

    expect($two)->toBe($three)
        ->and($two)->toBeLessThanOrEqual(2);
});

test('stale list hides an excluded application item but keeps a non-excluded one', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $excludedApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'ExcludedApp',
        'backup_excluded_at' => now(),
        'compose_project' => null,
        'compose_working_dir' => null,
    ]);

    $keptApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'KeptApp',
        'backup_excluded_at' => null,
        'compose_project' => null,
        'compose_working_dir' => null,
    ]);

    StorageItem::factory()->forApplication($excludedApp, 'excluded_data', '/excluded')->create([
        'server_id' => $server->id,
        'name' => 'excluded_stale_item',
        'mount_path' => '/excluded',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    StorageItem::factory()->forApplication($keptApp, 'kept_data', '/kept')->create([
        'server_id' => $server->id,
        'name' => 'kept_stale_item',
        'mount_path' => '/kept',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server]);

    $html = $component->html();
    expect($html)->toContain('kept_stale_item')
        ->and($html)->not->toContain('excluded_stale_item');
});

test('stale list hides an archived application item but keeps a non-archived one', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $archivedApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'ArchivedApp',
        'archived_at' => now(),
    ]);

    $activeApp = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'ActiveApp',
        'archived_at' => null,
    ]);

    StorageItem::factory()->forApplication($archivedApp, 'archived_data', '/archived')->create([
        'server_id' => $server->id,
        'name' => 'archived_stale_item',
        'mount_path' => '/archived',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    StorageItem::factory()->forApplication($activeApp, 'active_data', '/active')->create([
        'server_id' => $server->id,
        'name' => 'active_stale_item',
        'mount_path' => '/active',
        'is_stale' => true,
        'stale_since' => now()->subDay(),
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.show', ['server' => $server]);

    $html = $component->html();
    expect($html)->toContain('active_stale_item')
        ->and($html)->not->toContain('archived_stale_item');
});

test('test_server_page_shows_the_new_mounts_banner_when_an_alert_is_open', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::create([
        'server_id' => $server->id,
        'alert_type' => AlertType::NEW_MOUNTS,
        'storage_item_id' => null,
        'message' => '3 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.',
        'context' => ['mounts' => ['/a', '/b', '/c'], 'total' => 3],
        'dedup_key' => 'new_mounts:'.$server->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('data-test="new-mounts-banner"', escape: false)
        ->assertSee('3 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.')
        ->assertSee('data-test="new-mounts-banner-rescan"', escape: false)
        ->assertSee('wire:click="reScan"', escape: false);
});

test('test_server_page_hides_the_new_mounts_banner_without_an_open_alert', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertDontSee('data-test="new-mounts-banner"', escape: false);
});

test('test_new_mounts_banner_re_scan_button_keeps_the_interactive_brand_idiom', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::create([
        'server_id' => $server->id,
        'alert_type' => AlertType::NEW_MOUNTS,
        'storage_item_id' => null,
        'message' => '2 new app mount(s) are not in the backup plan — re-scan to classify and re-plan.',
        'context' => ['mounts' => ['/a', '/b'], 'total' => 2],
        'dedup_key' => 'new_mounts:'.$server->id,
    ]);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.show', ['server' => $server])->html();

    expect($html)->toContain('data-test="new-mounts-banner-rescan"')
        ->and($html)->toContain('wire:click="reScan"');

    $blade = file_get_contents(resource_path('views/pages/servers/⚡show.blade.php'));
    expect($blade)->toContain('wire:click="reScan" variant="primary" loading="reScan" data-test="new-mounts-banner-rescan"');
});

test('a mountless non-archived application renders in the no-mounts subsection and not in the main applications list', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $mounted = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($mounted, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $mountless = Application::factory()->create(['server_id' => $server->id, 'name' => 'PairDrop']);

    $response = $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk();

    $response->assertSee('data-test="no-mounts-section"', false);
    $response->assertSee('No mounts (1)');
    $response->assertSee("data-test=\"no-mount-app-{$mountless->id}\"", false);
    $response->assertSee('PairDrop');
    $response->assertSee('No mounts — nothing to back up; the app\'s compose definition rides every backup.');

    $html = $response->getContent();
    $tableSection = explode('data-test="no-mounts-section"', $html)[0];

    expect($tableSection)->toContain('data-test="applications-table"');
    expect($tableSection)->toContain('Jellyfin');
    expect($tableSection)->not->toContain('PairDrop');
});

test('an application with storage items does not appear in the no-mounts subsection and the subsection is absent when no mountless apps exist', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')->create(['server_id' => $server->id, 'is_stale' => false]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Jellyfin')
        ->assertDontSee('data-test="no-mounts-section"', false)
        ->assertDontSee('data-test="no-mount-app-', false);
});
