<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Edit-after-resolve UI (str-011, decided 2026-09-09).
 * For each of LIKELY/UNKNOWN/CONFIDENT resolved rows: Edit renders the
 * three-nature picker, picking a new nature updates the correction in place
 * (DB assert via UserClassificationCorrection), badge flips to the new nature,
 * and Cancel leaves everything untouched (no DB change, back to badge).
 */
test('editing a confirmed LIKELY row opens the picker and updating changes the correction', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data/cache';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::LIKELY,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    // Initial state: shows Confirmed badge with Edit button
    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Confirmed')
        ->assertSee('Derived')
        ->assertSeeHtml('data-test="edit-correction"', false);

    // Click Edit -> opens picker with three nature buttons + Cancel
    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSeeHtml('data-test="likely-override-persistent"', false)
        ->assertSeeHtml('data-test="likely-override-regeneratable"', false)
        ->assertSeeHtml('data-test="likely-override-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    // Pick a new nature (Persistent) -> updates correction in place
    $component->call('overrideLikely', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'))
        ->assertSee('Resolved: Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->path_signature)->toBe($signature);
});

test('canceling edit on a confirmed LIKELY row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data/cache';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::LIKELY,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false);

    // Click Cancel -> closes picker, no DB change
    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSee('Confirmed')
        ->assertSee('Derived');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::DERIVED);
});

test('editing a resolved UNKNOWN row opens the picker and updating changes the correction', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Resolved')
        ->assertSee('Persistent')
        ->assertSeeHtml('data-test="edit-correction"', false);

    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-unknown-actions"', false)
        ->assertSeeHtml('data-test="mark-persistent"', false)
        ->assertSeeHtml('data-test="mark-regeneratable"', false)
        ->assertSeeHtml('data-test="mark-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    $component->call('resolveUnknown', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your correction'))
        ->assertSee('Resolved: Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN)
        ->and($correction->path_signature)->toBe($signature);
});

test('canceling edit on a resolved UNKNOWN row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-unknown-actions"', false);

    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-unknown-actions"', false)
        ->assertSee('Resolved')
        ->assertSee('Persistent');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::PERSISTENT);
});

test('editing a resolved CONFIDENT row opens the picker and updating changes the correction', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);
    $signature = 'jellyfin:/cache/transcodes';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::CONFIDENT,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Resolved')
        ->assertSee('Derived')
        ->assertSeeHtml('data-test="edit-correction"', false);

    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-confident-actions"', false)
        ->assertSeeHtml('data-test="confident-override-persistent"', false)
        ->assertSeeHtml('data-test="confident-override-regeneratable"', false)
        ->assertSeeHtml('data-test="confident-override-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    $component->call('overrideConfident', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'))
        ->assertSee('Resolved: Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::CONFIDENT)
        ->and($correction->path_signature)->toBe($signature);
});

test('canceling edit on a resolved CONFIDENT row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);
    $signature = 'jellyfin:/cache/transcodes';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::CONFIDENT,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-confident-actions"', false);

    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-confident-actions"', false)
        ->assertSee('Resolved')
        ->assertSee('Derived');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::DERIVED);
});

test('clicking Edit on a resolved row toggles inline; clicking again cancels', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data/cache';

    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => $signature,
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::LIKELY,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSeeHtml('data-test="confirmed-likely"', false)
        ->assertSeeHtml('data-test="edit-correction"', false);

    // First click: opens picker
    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false);

    // Second click (same signature): cancels
    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSeeHtml('data-test="confirmed-likely"', false);
});
