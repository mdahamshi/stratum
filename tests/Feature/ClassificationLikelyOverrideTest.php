<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use App\Services\ClassificationEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * LIKELY override (Disagree + Edit) UI (str-011, decided 2026-09-09).
 * Mirrors CONFIDENT override: writing a UserClassificationCorrection
 * (original_tier = LIKELY) via PathSignatureBuilder + updateOrCreate on
 * (user_id, path_signature) makes the frozen engine's step-2 matcher settle
 * the path at EXPLICIT on the next run (step 2 outranks step-3 heuristic —
 * classification-model.md §3.1).
 */
test('overriding a LIKELY classification via Disagree writes a correction and flips the row to resolved', function (): void {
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

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Disagree')
        ->call('overrideLikely', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show')
        ->assertDontSee('Disagree')
        ->assertSee('Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('custom-app:/data/cache')
        ->and($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('a user cannot override a LIKELY classification on a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($other);

    // The mount() method authorizes 'view' on the server, which should fail for another user's server
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertForbidden();

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('overriding an already-overridden LIKELY path updates the correction in place', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'persistent');

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'derived')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'));

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->path_signature)->toBe('custom-app:/data/cache')
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('overriding a LIKELY path with a pre-existing correction overwrites it deliberately', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/data/cache',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Resolved')
        ->call('overrideLikely', $classification->id, 'derived');

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('only LIKELY classifications can be overridden — CONFIDENT is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'derived')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('only LIKELY classifications can be overridden — UNKNOWN is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/data']);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'derived')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('only LIKELY classifications can be overridden — EXPLICIT is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($application, 'data', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via docker label: daily',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertDontSee('Disagree')
        ->call('overrideLikely', $classification->id, 'derived')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('UNRESOLVED data_nature is rejected as an override target', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'unresolved')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('a LIKELY override is re-matched by the frozen engine as EXPLICIT on the next run', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);

    // Without a correction, the real container-bound engine resolves this via
    // the heuristic pattern at LIKELY — the ordering the override must beat.
    $fresh = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $before = app(ClassificationEngine::class)->resolve($fresh, UserClassificationCorrection::all());

    expect($before->tier)->toBe(Tier::LIKELY)
        ->and($before->data_nature)->toBe(DataNature::DERIVED);

    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('overrideLikely', $classification->id, 'regeneratable');

    $freshItem = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $reclassified = app(ClassificationEngine::class)->resolve($freshItem, UserClassificationCorrection::all());

    expect($reclassified->tier)->toBe(Tier::EXPLICIT)
        ->and($reclassified->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($reclassified->confidence)->toBe(100)
        ->and($reclassified->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally likely');
});

test('Disagree menu items are present for LIKELY rows and assert via data-test', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.classifications', ['server' => $server]);

    // Assert the dropdown container exists
    $component->assertSeeHtml('data-test="likely-disagree"', false);

    // Assert the three nature options exist in the menu
    $component->assertSeeHtml('data-test="likely-override-persistent"', false);
    $component->assertSeeHtml('data-test="likely-override-regeneratable"', false);
    $component->assertSeeHtml('data-test="likely-override-derived"', false);
});

test('likely row action group uses stacked-on-mobile layout', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-2', false);
});
