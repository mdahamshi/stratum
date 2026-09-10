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

/**
 * CONFIDENT override UI (build-order §2, CONFIDENT/EXPLICIT display-only
 * review). Design decided 2026-09-07: a user CAN disagree with a CONFIDENT
 * (curated-rule) classification — writing a UserClassificationCorrection
 * (original_tier = CONFIDENT) via PathSignatureBuilder + updateOrCreate on
 * (user_id, path_signature) makes the frozen engine's step-2 matcher settle
 * the path at EXPLICIT on the next run (step 2 outranks the step-3 curated
 * rule — classification-model.md §3.1). EXPLICIT app-declared paths are NOT
 * overridable: step 1 runs before step 2, so app-declared metadata always
 * wins. See .ai/rules/classification.md.
 */
test('overriding a CONFIDENT classification writes a correction and flips the row to resolved', function (): void {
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

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Disagree')
        ->call('overrideConfident', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'Overridden'))
        ->assertDontSee('Disagree')
        ->assertSee('Resolved')
        ->assertSee('Regeneratable')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('jellyfin:/cache/transcodes')
        ->and($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->original_tier)->toBe(Tier::CONFIDENT)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('a user cannot override a CONFIDENT classification on a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create(['storage_item_id' => $item->id]);

    $this->actingAs($other);

    Livewire::test('pages::classifications.index')
        ->call('overrideConfident', $classification->id, 'persistent')
        ->assertForbidden();

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('overriding an already-overridden path updates the correction in place', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('overrideConfident', $classification->id, 'persistent');

    Livewire::test('pages::classifications.index')
        ->call('overrideConfident', $classification->id, 'derived')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your override'));

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->path_signature)->toBe('jellyfin:/cache/transcodes')
        ->and($correction->original_tier)->toBe(Tier::CONFIDENT)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('overriding a CONFIDENT path with a pre-existing correction overwrites it deliberately', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->derived()->create(['storage_item_id' => $item->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Resolved')
        ->call('overrideConfident', $classification->id, 'derived');

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->original_tier)->toBe(Tier::CONFIDENT)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('only CONFIDENT classifications can be overridden — EXPLICIT app-declared is rejected', function (): void {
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

    Livewire::test('pages::classifications.index')
        ->assertDontSee('Disagree')
        ->call('overrideConfident', $classification->id, 'derived')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('only CONFIDENT classifications can be overridden — UNKNOWN is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/data']);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('overrideConfident', $classification->id, 'derived')
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('a CONFIDENT override is re-matched by the frozen engine as EXPLICIT on the next run', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);

    // Without a correction, the real container-bound engine resolves this via
    // the shipped curated rule at CONFIDENT — the ordering the override must
    // beat. This is the persisted "current run" row the override acts on.
    $fresh = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $before = app(ClassificationEngine::class)->resolve($fresh, UserClassificationCorrection::all());

    expect($before->tier)->toBe(Tier::CONFIDENT)
        ->and($before->data_nature)->toBe(DataNature::DERIVED);

    $classification = Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('overrideConfident', $classification->id, 'regeneratable');

    $freshItem = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $reclassified = app(ClassificationEngine::class)->resolve($freshItem, UserClassificationCorrection::all());

    expect($reclassified->tier)->toBe(Tier::EXPLICIT)
        ->and($reclassified->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($reclassified->confidence)->toBe(100)
        ->and($reclassified->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally confident');
});
