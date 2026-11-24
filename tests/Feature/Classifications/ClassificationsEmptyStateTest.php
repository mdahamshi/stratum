<?php

use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;

test('server with zero storage items shows the scope boundary callout and docs link', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('no storage items to classify')
        ->assertSee('https://docs.storvanta.app/using/what-gets-backed-up')
        ->assertSee('dark:text-blue-400');
});

test('server with at least one storage item does not show the scope boundary copy', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertDontSee('no storage items to classify');
});
