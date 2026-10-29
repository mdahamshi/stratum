<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use Livewire\Livewire;

test('classification detail page renders one server storage item and excludes another server', function (): void {
    $user = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/srv/owner-config')
        ->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    $otherServer = Server::factory()->create(['user_id' => $user->id]);
    $otherApplication = Application::factory()->create([
        'server_id' => $otherServer->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);
    $otherItem = StorageItem::factory()->forApplication($otherApplication, 'immich_data', '/srv/other-data')
        ->create(['server_id' => $otherServer->id]);
    Classification::factory()->create([
        'storage_item_id' => $otherItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Classification Results')
        ->assertSee('/srv/owner-config')
        ->assertSee('Jellyfin')
        ->assertDontSee('/srv/other-data')
        ->assertDontSee('Resolution log');
});

test('another user cannot access a server classification detail page (403)', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($other)
        ->get(route('servers.classifications', $server))
        ->assertForbidden();
});

test('classification detail page shows the per-filter empty state when the only item is filtered out', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->set('dataNatureFilters', [DataNature::UNRESOLVED->value])
        ->assertSee('No classifications match the current filters for this server.');
});

test('resolving an UNKNOWN classification on the detail page writes a correction for its path signature', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, DataNature::PERSISTENT->value);

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('jellyfin:/cache/transcodes')
        ->and($correction->data_nature)->toBe(DataNature::PERSISTENT);
});

test('servers.show renders an anchor to servers.classifications with data-test="view-classifications"', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->assertSee('data-test="view-classifications"', false)
        ->assertSee(route('servers.classifications', $server), false);
});
