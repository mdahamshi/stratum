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
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * Edit-after-resolve UI (str-011, decided 2026-09-09).
 * For each of LIKELY/UNKNOWN/CONFIDENT resolved rows: Edit renders the
 * three-nature picker, picking a new nature updates the correction in place
 * and immediately re-classifies + rebuilds the plan. The badge flips to the
 * new EXPLICIT classification (DB assert via UserClassificationCorrection +
 * new Classification row), and Cancel leaves everything untouched.
 */
test('unknown resolution action group uses stacked-on-mobile layout', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'my-app']);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('flex flex-col gap-1 sm:flex-row sm:flex-wrap sm:items-center', false);
});

test('editing a confirmed LIKELY row opens the picker and updating changes the correction and re-classifies', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []], // No docker label so correction wins
    ]);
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

    // Initial state: shows the effective EXPLICIT classification (from correction)
    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->assertSeeHtml('data-test="edit-correction"', false);

    // Click Edit -> opens picker with three nature buttons + Cancel
    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSeeHtml('data-test="likely-override-persistent"', false)
        ->assertSeeHtml('data-test="likely-override-regeneratable"', false)
        ->assertSeeHtml('data-test="likely-override-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    assertElementHasClass($component->html(), 'edit-cancel', 'border-zinc-200');
    assertElementLacksClass($component->html(), 'edit-cancel', 'bg-transparent');

    // Pick a new nature (Persistent) -> updates correction in place AND re-classifies
    $component->call('overrideLikely', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'))
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%');

    // Correction updated in place
    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->path_signature)->toBe($signature);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('canceling edit on a confirmed LIKELY row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false);

    // Click Cancel -> closes picker, no DB change
    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::DERIVED);
});

test('editing a resolved UNKNOWN row opens the picker and updating changes the correction and re-classifies', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->assertSeeHtml('data-test="edit-correction"', false);

    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-unknown-actions"', false)
        ->assertSeeHtml('data-test="mark-persistent"', false)
        ->assertSeeHtml('data-test="mark-regeneratable"', false)
        ->assertSeeHtml('data-test="mark-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    $component->call('resolveUnknown', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your correction'))
        ->assertSee('Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN)
        ->and($correction->path_signature)->toBe($signature);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('canceling edit on a resolved UNKNOWN row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-unknown-actions"', false);

    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-unknown-actions"', false)
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::PERSISTENT);
});

test('editing a resolved CONFIDENT row opens the picker and updating changes the correction and re-classifies', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->assertSeeHtml('data-test="edit-correction"', false);

    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-confident-actions"', false)
        ->assertSeeHtml('data-test="confident-override-persistent"', false)
        ->assertSeeHtml('data-test="confident-override-regeneratable"', false)
        ->assertSeeHtml('data-test="confident-override-derived"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    $component->call('overrideConfident', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'))
        ->assertSee('Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::CONFIDENT)
        ->and($correction->path_signature)->toBe($signature);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('canceling edit on a resolved CONFIDENT row leaves correction unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-confident-actions"', false);

    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-confident-actions"', false)
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::DERIVED);
});

test('clicking Edit on a resolved row toggles inline; clicking again cancels', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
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

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->assertSeeHtml('data-test="edit-correction"', false);

    // First click: opens picker
    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-likely-actions"', false);

    // Second click (same signature): cancels
    $component->call('toggleEdit', $signature)
        ->assertDontSeeHtml('data-test="edit-likely-actions"', false)
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%');
});

test('production-state regression: resolveUnknown appends an EXPLICIT row that keeps Edit', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);
    $signature = 'custom-app:/data';

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'backup plan regenerated.'))
        ->assertSeeHtml('data-test="resolved-explicit"', false)
        ->assertSeeHtml('data-test="edit-correction"', false);

    // Open the picker
    $component->call('toggleEdit', $signature)
        ->assertSeeHtml('data-test="edit-explicit-actions"', false)
        ->assertSeeHtml('data-test="edit-cancel"', false);

    $latest = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    // Pick a different nature
    $component->call('editCorrection', $latest->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your correction'))
        ->assertSeeHtml('data-test="resolved-explicit"', false)
        ->assertSeeHtml('data-test="edit-correction"', false);

    expect(UserClassificationCorrection::count())->toBe(1);
    $correction = UserClassificationCorrection::first();
    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN)
        ->and($correction->path_signature)->toBe($signature);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally unknown');
});

test('an app-declared EXPLICIT row renders no edit-correction and editCorrection rejects it', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'config_volume', '/config')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT,
        'data_nature' => DataNature::PERSISTENT,
        'reason' => 'EXPLICIT via docker label: hourly',
        'confidence' => 100,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertDontSeeHtml('data-test="edit-correction"', false);

    $component = Livewire::test('pages::servers.classifications', ['server' => $server]);

    expect(fn () => $component->instance()->editCorrection($classification->id, 'regeneratable'))
        ->toThrow(ValidationException::class);

    $component->call('editCorrection', $classification->id, 'regeneratable')
        ->assertHasErrors();
});

test('production-state regression: resolveUnknown then removeCorrection reverts to engine row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'backup plan regenerated.'))
        ->assertSeeHtml('data-test="remove-correction"', false);

    $latest = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    $component->call('removeCorrection', $latest->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Removed your correction'))
        ->assertSeeHtml('data-test="unknown-resolution-actions"', false)
        ->assertDontSeeHtml('data-test="resolved-explicit"', false)
        ->assertDontSeeHtml('data-test="resolved-correction"', false)
        ->assertDontSeeHtml('data-test="confirmed-likely"', false)
        ->assertDontSeeHtml('data-test="confident-resolved"', false)
        ->assertDontSeeHtml('data-test="edit-correction"', false)
        ->assertDontSeeHtml('data-test="remove-correction"', false);

    expect(UserClassificationCorrection::count())->toBe(0);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->reason)->not->toContain('EXPLICIT via personal correction:');
});

test('removeCorrection on a row with no correction throws ValidationException', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.classifications', ['server' => $server]);

    expect(fn () => $component->instance()->removeCorrection($classification->id))
        ->toThrow(ValidationException::class);

    $component->call('removeCorrection', $classification->id)
        ->assertHasErrors();
});

test('resolveUnknown on a stale item writes the correction and appends an EXPLICIT row for that stale item (fold-in)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'data_volume', '/opt/app/data')
        ->create([
            'server_id' => $server->id,
            'is_stale' => true,
        ]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show');

    $correction = UserClassificationCorrection::query()->where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('custom-app:/opt/app/data')
        ->and($correction->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($fresh)->not->toBeNull()
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown');
});
