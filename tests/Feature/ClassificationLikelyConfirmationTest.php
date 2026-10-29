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
 * LIKELY confirmation UI (build-order §2). Design decided 2026-09-06:
 * confirming a LIKELY row writes a UserClassificationCorrection
 * (original_tier = LIKELY) via PathSignatureBuilder + updateOrCreate on
 * (user_id, path_signature), AND immediately re-classifies + rebuilds the plan.
 * The engine's step-2 matcher re-matches the path at EXPLICIT on the next run
 * — "remember per exact path afterward" (classification-model.md §1).
 * Rationale in .ai/rules/classification.md.
 */
test('confirming a LIKELY classification writes a correction and immediately re-classifies to EXPLICIT', function (): void {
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
        ->assertSee('Confirm as Derived')
        ->call('confirmLikely', $classification->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'backup plan regenerated'))
        ->assertDontSee('Confirm as Derived')
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('custom-app:/data/cache')
        ->and($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::DERIVED)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('an item without a detected application stores a bare mount_path signature on confirmation', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'mount_path' => '/tmp',
        'application_id' => null,
    ]);
    $classification = Classification::factory()->likely()->create([
        'storage_item_id' => $item->id,
        'reason' => 'LIKELY via heuristic pattern: tmp',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('confirmLikely', $classification->id);

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('/tmp')
        ->and($correction->data_nature)->toBe(DataNature::DERIVED);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::DERIVED)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('a user cannot confirm a LIKELY classification on a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/cache']);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($other);

    // The mount() method authorizes 'view' on the server, which should fail for another user's server
    // This returns a 403 response from the mount
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertForbidden();

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('confirming an already-confirmed LIKELY path updates the correction in place and re-classifies', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('confirmLikely', $classification->id);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('confirmLikely', $classification->id)
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your correction'));

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->path_signature)->toBe('custom-app:/data/cache')
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);

    // New EXPLICIT classification row appended (now 3 total: original LIKELY + first confirm + second confirm)
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(3);
});

test('confirming a LIKELY path with a pre-existing correction overwrites it deliberately and re-classifies', function (): void {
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

    // Pre-existing correction from an UNKNOWN resolution (different nature than heuristic)
    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/data/cache',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $this->actingAs($user);

    // Initial state: shows the effective EXPLICIT classification from pre-existing correction
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->call('confirmLikely', $classification->id)
        // After confirmLikely: correction updated to heuristic nature (DERIVED), shows new EXPLICIT
        ->assertSee('Derived')
        ->assertSee('Explicit')
        ->assertSee('100%');

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->original_tier)->toBe(Tier::LIKELY)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);

    // New EXPLICIT classification row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2);
    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($fresh->data_nature)->toBe(DataNature::DERIVED)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100);
});

test('only LIKELY classifications can be confirmed', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($application, 'config', '/config')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 99,
        'reason' => 'CONFIDENT via curated rule: custom-app:/config',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('confirmLikely', $classification->id)
        ->assertHasErrors(['tier']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('a confirmation written by the action is re-matched by the engine as EXPLICIT', function (): void {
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
        ->call('confirmLikely', $classification->id);

    $freshItem = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $reclassified = app(ClassificationEngine::class)->resolve($freshItem, UserClassificationCorrection::all());

    expect($reclassified->tier)->toBe(Tier::EXPLICIT)
        ->and($reclassified->data_nature)->toBe(DataNature::DERIVED)
        ->and($reclassified->confidence)->toBe(100)
        ->and($reclassified->reason)->toBe('EXPLICIT via personal correction: derived, originally likely');
});
