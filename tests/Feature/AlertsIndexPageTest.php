<?php

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Jobs\ServerDiscoveryJob;
use App\Livewire\Alerts\BellIndicator;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\ConnectionProbe;
use App\Services\StorageDiscoveryService;
use Livewire\Livewire;

test('guests are redirected to login when visiting alerts', function (): void {
    $this->get(route('alerts.index'))->assertRedirect(route('login'));
});

test('an authenticated user can view their own alerts', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    $storageItem = StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'jellyfin_cache']);

    // Volume growth alert (amber badge)
    $growthAlert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::VOLUME_GROWTH,
        'storage_item_id' => $storageItem->id,
        'message' => 'Jellyfin cache grew 35 GB in 24 hours ⚠',
        'context' => [
            'growth_bytes' => 37580963840,
            'window_hours' => 24,
            'used_pct' => null,
            'mount' => '/var/lib/docker/volumes/jellyfin_cache',
            'contributions' => [],
            'data_nature' => 'DERIVED',
            'threshold_bytes' => 1073741824,
        ],
        'created_at' => now()->subHours(2),
    ]);

    // Disk usage alert (red badge)
    $diskAlert = Alert::factory()->diskUsage()->create([
        'server_id' => $server->id,
        'message' => 'Disk at 85% — build cache: +21 GB, logs: +4 GB',
        'context' => [
            'growth_bytes' => null,
            'window_hours' => 24,
            'used_pct' => 85.0,
            'mount' => '/',
            'contributions' => [
                ['label' => 'build cache', 'growth_bytes' => 22548578304],
                ['label' => 'logs', 'growth_bytes' => 4294967296],
            ],
            'threshold_pct' => 85,
        ],
        'created_at' => now()->subHours(5),
    ]);

    $this->actingAs($user);

    $this->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Alerts')
        ->assertSee('Web Host')
        ->assertSee('Jellyfin cache grew 35 GB in 24 hours')
        ->assertSee('Disk at 85% — build cache: +21 GB, logs: +4 GB')
        ->assertSee('Volume Growth')
        ->assertSee('Disk Usage')
        ->assertSee('2 hours ago')
        ->assertSee('5 hours ago');
});

test('a user cannot see another user server alerts', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    Alert::factory()->create(['server_id' => $server->id, 'message' => 'Secret alert']);

    $this->actingAs($other)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertDontSee('Owner Server')
        ->assertDontSee('Secret alert');
});

test('alerts show full history regardless of age', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Alert older than 7 days (should still show — no time window)
    Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Old alert',
        'created_at' => now()->subDays(10),
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Old alert');
});

test('alerts with identical created_at render in id-desc order', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $sharedCreatedAt = now()->subHours(2);

    $older = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Tie older',
        'created_at' => $sharedCreatedAt,
    ]);

    $newer = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Tie newer',
        'created_at' => $sharedCreatedAt,
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSeeInOrder(['Tie newer', 'Tie older']);
});

test('alerts are ordered newest first', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $older = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Older alert',
        'created_at' => now()->subHours(5),
    ]);

    $newer = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Newer alert',
        'created_at' => now()->subHours(1),
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSeeInOrder(['Newer alert', 'Older alert']);
});

test('volume growth alerts render with amber badge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::VOLUME_GROWTH,
        'message' => 'Test volume growth',
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Volume Growth')
        ->assertSee('amber'); // badge color
});

test('disk usage alerts render with red badge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->diskUsage()->create([
        'server_id' => $server->id,
        'message' => 'Test disk usage',
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Disk Usage')
        ->assertSee('red'); // badge color
});

test('the page shows an empty state when the user has no alerts', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('No alerts')
        ->assertSee('You have no alerts yet.');
});

test('the page shows an empty state when the user owns servers but has no alerts', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id, 'name' => 'My Server']);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('No alerts')
        ->assertSee('You have no alerts yet.')
        ->assertDontSee('My Server');
});

test('the alerts table renders named-cause contributions and disk usage threshold from context', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->diskUsage()->create([
        'server_id' => $server->id,
        'message' => 'Disk at 85% — build cache: +21 GB, logs: +4 GB',
        'context' => [
            'growth_bytes' => null,
            'window_hours' => 24,
            'used_pct' => 85.0,
            'mount' => '/',
            'contributions' => [
                ['label' => 'build cache', 'growth_bytes' => 22548578304],
                ['label' => 'logs', 'growth_bytes' => 4294967296],
            ],
            'threshold_pct' => 85,
        ],
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('85% used')
        ->assertSee('threshold 85%')
        ->assertSee('Named causes: build cache +21 GB, logs +4 GB');
});

test('the alerts table renders the volume growth threshold from context', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::VOLUME_GROWTH,
        'message' => 'test_volume grew 2 GB in 24 hours ⚠',
        'context' => [
            'growth_bytes' => 2147483648,
            'window_hours' => 24,
            'used_pct' => null,
            'mount' => '/data',
            'contributions' => [],
            'data_nature' => 'PERSISTENT',
            'threshold_bytes' => 1073741824,
        ],
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('threshold 1 GB');
});

test('alerts without a structured context render without the detail line', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Legacy alert without context',
        'context' => null,
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Legacy alert without context')
        ->assertDontSee('Named causes')
        ->assertDontSee('threshold');
});

test('alert context growth bytes are formatted through ByteSize', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $storageItem = StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'test_volume']);

    // Create alert with known growth bytes (2 GB = 2147483648 bytes)
    Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::VOLUME_GROWTH,
        'storage_item_id' => $storageItem->id,
        'message' => 'test_volume grew 2 GB in 24 hours ⚠',
        'context' => [
            'growth_bytes' => 2147483648,
            'window_hours' => 24,
            'used_pct' => null,
            'mount' => '/data',
            'contributions' => [],
            'data_nature' => 'PERSISTENT',
            'threshold_bytes' => 1073741824,
        ],
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('test_volume grew 2 GB in 24 hours');
});

test('the alerts table renders as a horizontally scrollable region', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->create(['server_id' => $server->id]);

    $this->actingAs($user);

    $html = $this->get(route('alerts.index'))->getContent();

    assertScrollRegion($html, 'Alerts', 'min-w-[48rem]');

    // The trailing Actions cell pins to the right edge so Dismiss/Delete stay
    // reachable while the table scrolls horizontally.
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//*[@data-test="alert-delete"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('alerts are paginated', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    for ($i = 0; $i < 30; $i++) {
        Alert::factory()->create([
            'server_id' => $server->id,
            'message' => "Alert {$i}",
            'created_at' => now()->subMinutes($i),
        ]);
    }

    $this->actingAs($user);

    $this->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Alert 0')
        ->assertDontSee('Alert 29');

    $this->get(route('alerts.index', ['page' => 2]))
        ->assertOk()
        ->assertSee('Alert 29');
});

test('alerts from multiple servers render in one flat table newest first', function (): void {
    $user = User::factory()->create();
    $serverA = Server::factory()->create(['user_id' => $user->id, 'name' => 'Server A']);
    $serverB = Server::factory()->create(['user_id' => $user->id, 'name' => 'Server B']);

    Alert::factory()->create([
        'server_id' => $serverA->id,
        'message' => 'A older',
        'created_at' => now()->subHours(5),
    ]);

    Alert::factory()->create([
        'server_id' => $serverB->id,
        'message' => 'B newer',
        'created_at' => now()->subHours(1),
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSeeInOrder(['B newer', 'A older'])
        ->assertSee('Server A')
        ->assertSee('Server B');
});

test('an alert row links to its server page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    Alert::factory()->create(['server_id' => $server->id, 'message' => 'Linked alert']);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->assertOk()
        ->assertSee(route('servers.show', $server), false);

    $this->get(route('alerts.index'))
        ->assertOk()
        ->assertSee(route('servers.show', $server), false);
});

test('an out-of-range page shows the fallback row and never the empty state', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Alert::factory()->count(26)->create([
        'server_id' => $server->id,
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index', ['page' => 99]))
        ->assertOk()
        ->assertSee('No alerts to show')
        ->assertDontSee('You have no alerts yet');
});

test('deleting an alert removes the row from the page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Delete me',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->call('deleteAlert', $alert->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success')
        ->assertDontSee('Delete me');

    $this->assertDatabaseMissing('alerts', ['id' => $alert->id]);
});

test('a user cannot delete an alert on another user\'s server', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $alert = Alert::factory()->create(['server_id' => $server->id]);

    $this->actingAs($other);

    Livewire::test('pages::alerts.index')
        ->call('deleteAlert', $alert->id)
        ->assertForbidden();

    $this->assertDatabaseHas('alerts', ['id' => $alert->id]);
});

test('the delete confirmation modal opens and confirms deletion', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Confirm me',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::alerts.index')
        ->call('confirmDeleteAlert', $alert->id)
        ->assertSet('confirmingDeleteAlertId', $alert->id)
        ->assertSee('Delete this alert?');

    $component->call('deleteAlert', $alert->id)
        ->assertHasNoErrors()
        ->assertSet('confirmingDeleteAlertId', null)
        ->assertDontSee('Confirm me');

    $this->assertDatabaseMissing('alerts', ['id' => $alert->id]);
});

test('dismissing a SERVER_UNREACHABLE alert is rejected with no dismissal row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::SERVER_UNREACHABLE,
        'message' => 'Server unreachable — storage measurement failed',
        'dedup_key' => "server_unreachable:{$server->id}",
    ]);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->call('dismissAlert', $alert->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger');

    expect(AlertDismissal::query()->count())->toBe(0);
    expect(Alert::query()->find($alert->id))->not->toBeNull();
});

test('a NEW_APPS alert row is dismissible and creates a dismissal row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::NEW_APPS,
        'message' => 'New apps detected: pairdrop',
        'dedup_key' => "new_apps:{$server->id}",
    ]);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->assertSee('data-test="alert-dismiss"', false)
        ->call('dismissAlert', $alert->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success');

    expect(AlertDismissal::query()
        ->where('server_id', $server->id)
        ->where('dedup_key', "new_apps:{$server->id}")
        ->exists())->toBeTrue();
    expect(Alert::query()->find($alert->id))->not->toBeNull();
});

test('a SERVER_UNREACHABLE alert row renders no Dismiss button and creates no dismissal row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $alert = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::SERVER_UNREACHABLE,
        'message' => 'Server unreachable — storage measurement failed',
        'dedup_key' => "server_unreachable:{$server->id}",
    ]);

    $this->actingAs($user);

    Livewire::test('pages::alerts.index')
        ->assertDontSee('data-test="alert-dismiss"', false)
        ->call('dismissAlert', $alert->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger');

    expect(AlertDismissal::query()->count())->toBe(0);
});

test('an un-stale transition purges the dismissal and a scan purges the new_mounts dismissal', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app = Application::factory()->create(['server_id' => $server->id]);
    $staleItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'name' => 'pg_data',
        'host_path' => '/var/lib/postgresql/data',
        'mount_path' => '/var/lib/postgresql/data',
        'is_stale' => true,
        'stale_since' => now()->subHours(2),
    ]);

    AlertDismissal::query()->create([
        'server_id' => $server->id,
        'dedup_key' => "required_mount_gone:{$staleItem->id}",
    ]);
    AlertDismissal::query()->create([
        'server_id' => $server->id,
        'dedup_key' => "new_mounts:{$server->id}",
    ]);

    // Un-stale transition: the real upsert path marks the item fresh (stale_since null).
    $service = app(StorageDiscoveryService::class);
    $ref = new ReflectionClass($service);
    $method = $ref->getMethod('upsertMount');
    $method->setAccessible(true);
    $fresh = $method->invoke($service, $server, $app, [
        'type' => 'bind',
        'name' => '',
        'source' => '/var/lib/postgresql/data',
        'destination' => '/var/lib/postgresql/data',
    ], []);

    expect($fresh->stale_since)->toBeNull();
    expect(AlertDismissal::query()
        ->where('server_id', $server->id)
        ->where('dedup_key', "required_mount_gone:{$staleItem->id}")
        ->exists())->toBeFalse();

    // Scan purge for new_mounts.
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

    expect(AlertDismissal::query()
        ->where('server_id', $server->id)
        ->where('dedup_key', "new_mounts:{$server->id}")
        ->exists())->toBeFalse();
});

test('the page renders a muted Dismissed badge and BellIndicator unseenCount excludes dismissed alerts', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $dismissed = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::NEW_MOUNTS,
        'message' => 'Dismissed mount alert',
        'dedup_key' => "new_mounts:{$server->id}",
        'created_at' => now(),
    ]);
    $active = Alert::factory()->create([
        'server_id' => $server->id,
        'alert_type' => AlertType::REQUIRED_MOUNT_GONE,
        'message' => 'Active coverage gap alert',
        'dedup_key' => 'required_mount_gone:999',
        'created_at' => now()->subMinute(),
    ]);

    AlertDismissal::query()->create([
        'server_id' => $server->id,
        'dedup_key' => "new_mounts:{$server->id}",
    ]);

    $this->actingAs($user);

    $this->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Dismissed')
        ->assertSee('data-test="alert-dismissed"', false)
        ->assertSee('data-test="alert-dismiss"', false);

    // Bell excludes dismissed, counts the active one.
    $user->alerts_seen_at = null;
    $user->save();

    Livewire::test(BellIndicator::class)
        ->assertSee('1');
});
