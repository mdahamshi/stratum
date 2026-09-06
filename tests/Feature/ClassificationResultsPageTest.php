<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;

test('guests are redirected to login when visiting classification results', function (): void {
    $this->get(route('classifications.index'))->assertRedirect(route('login'));
});

test('an authenticated user can view their own classification results', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'confidence' => 98,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);

    $this->actingAs($user)
        ->get(route('classifications.index'))
        ->assertOk()
        ->assertSee('Classification Results')
        ->assertSee('Web Host')
        ->assertSee('Jellyfin')
        ->assertSee('/cache/transcodes')
        ->assertSee('Derived')
        ->assertSee('Confident')
        ->assertSee('98%')
        ->assertSee('CONFIDENT via curated rule: jellyfin:/cache*');
});

test('a user cannot see another user server classifications', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($application, 'data', '/data')
        ->create(['server_id' => $server->id]);
    Classification::factory()->create(['storage_item_id' => $item->id]);

    $this->actingAs($other)
        ->get(route('classifications.index'))
        ->assertOk()
        ->assertDontSee('Owner Server')
        ->assertDontSee('/data');
});

test('filtering by data_nature returns the expected subset', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $app2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Immich']);

    $persistentItem = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);
    $derivedItem = StorageItem::factory()->forApplication($app2, 'immich_cache', '/cache')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);
    Classification::factory()->create([
        'storage_item_id' => $derivedItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: immich:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->set('dataNatureFilter', 'persistent')
        ->assertSee('Jellyfin')
        ->assertSee('/config')
        ->assertDontSee('Immich')
        ->assertDontSee('/cache');
});

test('filtering by tier returns the expected subset', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $app2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Postgres']);

    $confidentItem = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);
    $unknownItem = StorageItem::factory()->forApplication($app2, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $confidentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);
    Classification::factory()->create([
        'storage_item_id' => $unknownItem->id,
        'data_nature' => DataNature::UNRESOLVED,
        'tier' => Tier::UNKNOWN,
        'confidence' => 0,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->set('tierFilter', 'unknown')
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Unresolved')
        ->assertSee('Unknown')
        ->assertDontSee('Jellyfin')
        ->assertDontSee('/config');
});

test('each data_nature and tier renders with its canonical label', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $cases = [
        [DataNature::PERSISTENT, Tier::EXPLICIT, 100, 'EXPLICIT via docker label: daily'],
        [DataNature::REGENERATABLE, Tier::CONFIDENT, 92, 'CONFIDENT via curated rule: immich:/data/thumbs*'],
        [DataNature::DERIVED, Tier::LIKELY, 60, 'LIKELY via heuristic pattern: cache'],
        [DataNature::UNRESOLVED, Tier::UNKNOWN, 0, 'UNKNOWN: no signal matched'],
    ];

    foreach ($cases as [$nature, $tier, $confidence, $reason]) {
        $app = Application::factory()->create(['server_id' => $server->id]);
        $item = StorageItem::factory()->forApplication($app, fake()->word().'_data', '/'.fake()->word())
            ->create(['server_id' => $server->id]);
        Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => $nature,
            'tier' => $tier,
            'confidence' => $confidence,
            'reason' => $reason,
        ]);
    }

    $response = $this->actingAs($user)->get(route('classifications.index'));

    $response->assertOk()
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('Regeneratable')
        ->assertSee('Confident')
        ->assertSee('Derived')
        ->assertSee('Likely')
        ->assertSee('Unresolved')
        ->assertSee('Unknown');
});

test('the page shows an empty state when the user has no servers', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('classifications.index'))
        ->assertOk()
        ->assertSee('No classification results yet')
        ->assertSee('Add a server');
});

test('the page shows per-filter empty state when filters match nothing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->set('tierFilter', 'unknown')
        ->assertSee('No classifications match the current filters for this server.');
});
