<?php

use App\Enums\DataNature;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Application;
use App\Models\BackupPlan;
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
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'and generated a new backup plan.'))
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

    // Also persists a BackupPlan with items carrying the classification policy
    expect(BackupPlan::count())->toBe(1);

    $plan = BackupPlan::first();

    expect($plan->server_id)->toBe($server->id)
        ->and($plan->generated_at)->not->toBeNull()
        ->and($plan->previous_plan_id)->toBeNull();

    $planItem = $plan->items()->first();

    expect($planItem)->not->toBeNull()
        ->and($planItem->storage_item_id)->toBe($item->id)
        ->and($planItem->classification_id)->toBe($fresh->id)
        ->and($planItem->policy)->not->toBeNull();
});

test('resolving an UNKNOWN via the UI immediately re-classifies and renders the path as explicitly resolved', function (): void {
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'backup plan regenerated.'))
        ->assertSee('EXPLICIT via personal correction: regeneratable, originally unknown')
        // Latest-only display: the resolved UNKNOWN row is replaced by the fresh
        // EXPLICIT row, never rendered beside it.
        ->assertDontSeeHtml('data-test="resolved-correction"')
        ->assertSeeHtml('data-test="resolved-explicit"', false)
        ->assertSeeHtml('data-test="edit-correction"', false)
        ->assertDontSee('Mark as persistent')
        ->assertDontSeeHtml('data-test="unknown-resolution-actions"');

    // Original unresolved + new explicit from auto-reclassify = 2
    expect(Classification::count())->toBe(2);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->confidence)->toBe(100)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally unknown');

    expect(BackupPlan::count())->toBe(1);
});

test('resolving an UNKNOWN then manually re-classifying appends a second explicit row', function (): void {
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('resolveUnknown', $classification->id, 'regeneratable')
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'and generated a new backup plan.'))
        ->assertSee('EXPLICIT via personal correction: regeneratable, originally unknown')
        ->assertSeeHtml('data-test="resolved-explicit"', false)
        ->assertSeeHtml('data-test="edit-correction"', false);

    // Original unresolved + auto-reclassify from resolveUnknown + manual reclassify = 3
    expect(Classification::count())->toBe(3);

    $fresh = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($fresh->confidence)->toBe(100)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: regeneratable, originally unknown');

    expect(BackupPlan::count())->toBe(2);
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'No storage items to classify.'));

    expect(Classification::count())->toBe(0);
    expect(BackupPlan::count())->toBe(0);
});

test('a user cannot re-classify a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    StorageItem::factory()->create(['server_id' => $server->id, 'application_id' => null, 'mount_path' => '/data']);

    $this->actingAs($other);

    // The mount() method authorizes 'view' on the server, which should fail for another user's server
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->assertForbidden();

    expect(Classification::count())->toBe(0);
});

test('reclassifying a CONNECTING server toasts info and writes nothing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Scanning Host',
        'connection_status' => ServerConnectionStatus::CONNECTING,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'A scan is in progress — try again when it completes.'));

    expect(Classification::count())->toBe(0);
    expect(BackupPlan::count())->toBe(0);
});

test('reclassifying a DISCOVERING server toasts info and writes nothing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Scanning Host',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'A scan is in progress — try again when it completes.'));

    expect(Classification::count())->toBe(0);
    expect(BackupPlan::count())->toBe(0);
});

test('reclassifying a stale DISCOVERING server proceeds', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Stale Host',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);
    // Force updated_at to a stale value (not in $fillable, so update() ignores it)
    $server->forceFill(['updated_at' => now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS + 1)])->save();
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => ['labels' => []],
    ]);
    StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'and generated a new backup plan.'));

    expect(Classification::count())->toBe(1);
    expect(BackupPlan::count())->toBe(1);
});

test('reclassifying a FAILED server proceeds', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Failed Host',
        'connection_status' => ServerConnectionStatus::FAILED,
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => ['labels' => []],
    ]);
    StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'and generated a new backup plan.'));

    expect(Classification::count())->toBe(1);
    expect(BackupPlan::count())->toBe(1);
});

test('a second reclassify appends a new plan with previous_plan_id', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => ['labels' => []],
    ]);
    StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $this->actingAs($user);

    // First reclassify creates the initial plan
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success');

    expect(BackupPlan::count())->toBe(1);
    $firstPlan = BackupPlan::first();

    // Second reclassify appends a new plan linking to the first
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('reclassify')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success');

    expect(BackupPlan::count())->toBe(2);
    $secondPlan = BackupPlan::latest('id')->first();

    expect($secondPlan->previous_plan_id)->toBe($firstPlan->id);
});
