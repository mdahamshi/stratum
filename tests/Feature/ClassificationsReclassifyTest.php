<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;

/**
 * Manual re-classification trigger UI (build-order §2). The per-server
 * Re-classify button runs the real engine via App\Services\ClassificationRunner
 * and renders the appended Classification rows.
 */
test('the re-classify button renders in each server heading', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->assertSee('Web Host')
        ->assertSee('Re-classify')
        ->assertSeeHtml('data-test="reclassify"');
});

test('clicking re-classify persists a real classification row and the page renders it', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('reclassify', $server->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'Re-classified 1 volume(s).'))
        ->assertSee('Jellyfin')
        ->assertSee('/config')
        ->assertSee('99%')
        ->assertSee('CONFIDENT via curated rule: jellyfin:/config');

    expect(Classification::count())->toBe(1);

    $fresh = Classification::first();

    expect($fresh->storage_item_id)->toBe($item->id)
        ->and($fresh->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($fresh->tier)->toBe(Tier::CONFIDENT)
        ->and($fresh->confidence)->toBe(99)
        ->and($fresh->reason)->toBe('CONFIDENT via curated rule: jellyfin:/config');
});

test('re-classifying after resolving an UNKNOWN via the UI renders the path as explicitly resolved', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('resolveUnknown', $classification->id, 'regeneratable')
        ->call('reclassify', $server->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Re-classified 1 volume(s).'))
        ->assertSee('EXPLICIT via personal correction: regeneratable, originally unknown')
        // Latest-only display: the resolved UNKNOWN row is replaced by the fresh
        // EXPLICIT row, never rendered beside it.
        ->assertDontSeeHtml('data-test="resolved-correction"')
        ->assertDontSee('Mark as persistent')
        ->assertDontSeeHtml('data-test="unknown-resolution-actions"');

    expect(Classification::count())->toBe(2);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->confidence)->toBe(100)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally unknown');
});

test('reclassifying a server with only stale items toasts an info state and persists nothing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => null,
        'mount_path' => '/gone',
        'is_stale' => true,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('reclassify', $server->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'No storage items to classify.'));

    expect(Classification::count())->toBe(0);
});

test('a user cannot re-classify a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    StorageItem::factory()->create(['server_id' => $server->id, 'application_id' => null, 'mount_path' => '/data']);

    $this->actingAs($other);

    Livewire::test('pages::classifications.index')
        ->call('reclassify', $server->id)
        ->assertForbidden();

    expect(Classification::count())->toBe(0);
});
