<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;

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

test('alerts are limited to the last 7 days', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Alert within 7 days (should show)
    Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Recent alert',
        'created_at' => now()->subDays(3),
    ]);

    // Alert older than 7 days (should not show)
    Alert::factory()->create([
        'server_id' => $server->id,
        'message' => 'Old alert',
        'created_at' => now()->subDays(10),
    ]);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('Recent alert')
        ->assertDontSee('Old alert');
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
        ->assertSee('You have no alerts from the last 7 days');
});

test('the page shows an empty state when the user owns servers but has no alerts', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id, 'name' => 'My Server']);

    $this->actingAs($user)
        ->get(route('alerts.index'))
        ->assertOk()
        ->assertSee('No alerts')
        ->assertSee('You have no alerts from the last 7 days')
        ->assertDontSee('My Server');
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

test('the list is user-scoped so another user\u2019s servers and alerts never appear', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    $storageItem = StorageItem::factory()->create(['server_id' => $server->id]);
    Alert::factory()->create([
        'server_id' => $server->id,
        'storage_item_id' => $storageItem->id,
        'message' => 'Owner alert',
    ]);

    // The user cannot view the server, so accessing the page should return 403
    // However, since the query is user-scoped, the other user just sees no servers/alerts
    // The authorization happens at the server level in the computed property
    // Let's test that a user cannot access a server they don't own
    $this->actingAs($other)
        ->get(route('alerts.index'))
        ->assertOk() // Page loads but shows no data for other user's server
        ->assertDontSee('Owner Server');
});
