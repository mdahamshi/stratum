<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use App\Services\ClassificationEngine;
use Illuminate\Support\Facades\DB;

test('classification filter groups render with visible labels on load', function (): void {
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

    $this->actingAs($user);

    $html = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->html();

    // Slice between the data-nature-filters and tier-filters anchors to isolate
    // the Data nature checkbox group from other occurrences of these strings
    // (table headers, badges, modals).
    $dataNatureStart = strpos($html, 'data-test="data-nature-filters"');
    $tierStart = strpos($html, 'data-test="tier-filters"');

    expect($dataNatureStart)->not->toBeFalse();
    expect($tierStart)->not->toBeFalse();

    $dataNatureSlice = substr($html, $dataNatureStart, $tierStart - $dataNatureStart);

    expect($dataNatureSlice)->toContain('Data nature');
    // Assert all DataNature enum labels appear in this slice
    foreach (DataNature::cases() as $nature) {
        expect($dataNatureSlice)->toContain($nature->label());
    }

    // Slice the Tier group from its anchor to the clear-filters button (or end of filters area)
    $clearFiltersStart = strpos($html, 'data-test="clear-filters"');
    if ($clearFiltersStart === false) {
        $clearFiltersStart = strlen($html);
    }
    $tierSlice = substr($html, $tierStart, $clearFiltersStart - $tierStart);

    expect($tierSlice)->toContain('Tier');
    foreach (Tier::cases() as $tier) {
        expect($tierSlice)->toContain($tier->label());
    }
});

test('each data_nature and tier checkbox renders its label as visible text', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $cases = [
        [DataNature::REGENERATABLE, Tier::CONFIDENT, 92, 'CONFIDENT via curated rule: immich:/data/thumbs*'],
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

    $this->actingAs($user);

    $html = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->html();

    $dataNatureStart = strpos($html, 'data-test="data-nature-filters"');
    $tierStart = strpos($html, 'data-test="tier-filters"');
    $clearFiltersStart = strpos($html, 'data-test="clear-filters"');
    if ($clearFiltersStart === false) {
        $clearFiltersStart = strlen($html);
    }

    expect($dataNatureStart)->not->toBeFalse();
    expect($tierStart)->not->toBeFalse();

    $dataNatureSlice = substr($html, $dataNatureStart, $tierStart - $dataNatureStart);
    $tierSlice = substr($html, $tierStart, $clearFiltersStart - $tierStart);

    // These specific labels must appear in their respective group slices,
    // not just anywhere on the page (table badges, headers, modals).
    expect($dataNatureSlice)->toContain('Regeneratable');
    expect($dataNatureSlice)->toContain('Unresolved');
    expect($tierSlice)->toContain('Confident');
    expect($tierSlice)->toContain('Unknown');
});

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

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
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
        ->call('toggleServer', $server->id)
        ->set('dataNatureFilters', ['persistent'])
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
        ->call('toggleServer', $server->id)
        ->set('tierFilters', ['unknown'])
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

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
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
        ->assertSee('Add a server')
        ->assertSeeHtml('data-test="add-first-server"');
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
        ->call('toggleServer', $server->id)
        ->set('tierFilters', ['unknown'])
        ->assertSee('No classifications match the current filters for this server.');
});

test('un-filter: clearing all filters shows all rows', function (): void {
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
        ->call('toggleServer', $server->id)
        ->set('dataNatureFilters', ['persistent'])
        ->assertSee('/config')
        ->assertSee('Jellyfin')
        ->assertDontSee('/cache')
        ->assertDontSee('Immich')
        // Now clear both filter arrays on the SAME instance
        ->set('dataNatureFilters', [])
        ->set('tierFilters', [])
        ->assertSee('/config')
        ->assertSee('/cache')
        ->assertSee('Immich')
        ->assertSee('Jellyfin');
});

test('multi-select within one group: dataNatureFilters = [persistent, derived] matches both', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Multi Host']);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Postgres']);
    $app2 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Immich']);

    $persistentItem = StorageItem::factory()->forApplication($app1, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $server->id]);
    $derivedItem = StorageItem::factory()->forApplication($app2, 'immich_cache', '/cache')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via docker label: daily',
    ]);
    Classification::factory()->create([
        'storage_item_id' => $derivedItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: immich:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        // With no filters, both should be visible
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Persistent')
        ->assertSee('Immich')
        ->assertSee('/cache')
        ->assertSee('Derived')
        // Filter to both persistent and derived - both should match (OR semantics)
        ->set('dataNatureFilters', ['persistent', 'derived'])
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Persistent')
        ->assertSee('Immich')
        ->assertSee('/cache')
        ->assertSee('Derived')
        // Filter to only persistent - derived should be hidden
        ->set('dataNatureFilters', ['persistent'])
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Persistent')
        ->assertDontSee('Immich')
        ->assertDontSee('/cache')
        ->assertDontSee('CONFIDENT via curated rule: immich:/cache*')
        // Filter to only derived - persistent should be hidden
        ->set('dataNatureFilters', ['derived'])
        ->assertDontSee('Postgres')
        ->assertDontSee('/var/lib/postgresql/data')
        ->assertDontSee('EXPLICIT via docker label: daily')
        ->assertSee('Immich')
        ->assertSee('/cache')
        ->assertSee('Derived');
});

test('CONFIDENT classifications render their review surface plus the designed Disagree override affordance', function (): void {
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

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Derived')
        ->assertSee('Confident')
        ->assertSee('98%')
        ->assertSeeHtml('data-test="confident-disagree"')
        ->assertSee('Disagree')
        ->assertDontSee('Confirm as')
        ->assertDontSeeHtml('data-test="mark-persistent"')
        ->assertDontSeeHtml('data-test="confirm-likely"');
});

test('EXPLICIT classifications render their review surface with no action affordance', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Db Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Postgres']);
    $item = StorageItem::factory()->forApplication($application, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via docker label: daily',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%')
        ->assertSee('EXPLICIT via docker label: daily')
        ->assertDontSeeHtml('data-test="confident-disagree"')
        ->assertDontSee('Disagree')
        ->assertDontSee('Mark as persistent')
        ->assertDontSeeHtml('data-test="confirm-likely"');
});

test('marking an UNKNOWN classification creates a correction and immediately re-classifies to EXPLICIT', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Mark as persistent')
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'backup plan regenerated'))
        ->assertDontSee('Mark as persistent')
        ->assertSee('Persistent')
        ->assertSee('Explicit')
        ->assertSee('100%');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('jellyfin:/cache/transcodes')
        ->and($correction->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN)
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('resolving an UNKNOWN classification populates audit fields (size_bytes, mount_type, host_os, host_application)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Ubuntu 24.04 LTS']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin', 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create([
            'server_id' => $server->id,
            'size_bytes' => 10_000_000_000,
            'mount_type' => MountType::BIND,
        ]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('resolveUnknown', $classification->id, 'persistent');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->size_bytes)->toBe(10_000_000_000)
        ->and($correction->mount_type)->toBe(MountType::BIND)
        ->and($correction->host_os)->toBe('Ubuntu 24.04 LTS')
        ->and($correction->host_application)->toBe('Jellyfin');
});

test('confirming a LIKELY classification populates audit fields (size_bytes, mount_type, host_os, host_application)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Debian 12']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app', 'name' => 'Custom App']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/data/cache')
        ->create([
            'server_id' => $server->id,
            'size_bytes' => 5_000_000_000,
            'mount_type' => MountType::VOLUME,
        ]);
    $classification = Classification::factory()->likely()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('confirmLikely', $classification->id);

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->size_bytes)->toBe(5_000_000_000)
        ->and($correction->mount_type)->toBe(MountType::VOLUME)
        ->and($correction->host_os)->toBe('Debian 12')
        ->and($correction->host_application)->toBe('Custom App');
});

test('a resolved-derived path appears under dataNatureFilter=derived despite raw UNRESOLVED row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);

    // Item 1: UNKNOWN raw classification, user resolves as DERIVED
    $resolvedItem = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $resolvedClassification = Classification::factory()->unresolved()->create(['storage_item_id' => $resolvedItem->id]);

    // Item 2: Another UNKNOWN item that is NOT resolved
    $unresolvedItem = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $unresolvedItem->id]);

    // User resolves first item as DERIVED
    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $resolvedClassification->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->set('dataNatureFilters', ['derived'])
        ->assertSee('/cache/transcodes')
        ->assertDontSee('/config');

    // Also test tierFilter=explicit shows the resolved item
    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->set('tierFilters', ['explicit'])
        ->assertSee('/cache/transcodes')
        ->assertDontSee('/config');
});

test('an item without a detected application stores a bare mount_path signature', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/var/lib/postgresql/data']);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'derived');

    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();

    expect($correction)->not->toBeNull()
        ->and($correction->path_signature)->toBe('/var/lib/postgresql/data')
        ->and($correction->data_nature)->toBe(DataNature::DERIVED);
});

test('a user cannot resolve a classification on a server another user owns', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/data']);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($other);

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertForbidden();

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('resolving a path that already has a correction updates it in place', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'persistent');

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'regeneratable')
        ->assertDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Updated your correction'));

    expect(UserClassificationCorrection::count())->toBe(1);

    $correction = UserClassificationCorrection::first();

    expect($correction->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($correction->path_signature)->toBe('jellyfin:/cache/transcodes')
        ->and($correction->source_classification_resolution_id)->toBe($classification->id);
});

test('only UNKNOWN classifications can be resolved', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($application, 'data', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'confidence' => 92,
        'reason' => 'CONFIDENT via curated rule',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertHasErrors(['data_nature']);

    expect(UserClassificationCorrection::count())->toBe(0);
});

test('a correction written by the resolution action is re-matched by the engine as EXPLICIT', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('resolveUnknown', $classification->id, 'persistent');

    $freshItem = StorageItem::with(['server', 'application'])->findOrFail($item->id);
    $reclassified = app(ClassificationEngine::class)->resolve($freshItem, UserClassificationCorrection::all());

    expect($reclassified->tier)->toBe(Tier::EXPLICIT)
        ->and($reclassified->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($reclassified->confidence)->toBe(100)
        ->and($reclassified->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown');
});

test('re-running classification appends history but the page shows only the latest result per volume', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Media Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Immich']);
    $item = StorageItem::factory()->forApplication($application, 'immich_config', '/config')
        ->create(['server_id' => $server->id]);

    // First classification run: PERSISTENT / CONFIDENT.
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: immich:/config',
    ]);

    // Append-only re-classification run: DERIVED / EXPLICIT. The volume is the
    // unit here, so the first row must never render beside this one — the
    // duplicates bug surfaced both rows for volumes re-classified more than once.
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::EXPLICIT,
        'reason' => 'EXPLICIT via personal correction: derived, originally confident',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Immich')
        ->assertSee('/config')
        ->assertSee('Derived')
        ->assertSee('EXPLICIT via personal correction: derived, originally confident')
        // The first run's row (its reason) is gone entirely.
        ->assertDontSee('CONFIDENT via curated rule: immich:/config');
});

test('server accordion: all server sections collapsed by default', function (): void {
    $user = User::factory()->create();
    $server1 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Beta Server']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'App1']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'App2']);

    $item1 = StorageItem::factory()->forApplication($app1, 'vol1', '/data1')
        ->create(['server_id' => $server1->id]);
    $item2 = StorageItem::factory()->forApplication($app2, 'vol2', '/data2')
        ->create(['server_id' => $server2->id]);

    Classification::factory()->create(['storage_item_id' => $item1->id, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);
    Classification::factory()->create(['storage_item_id' => $item2->id, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // All servers collapsed by default — section markers present, content hidden
    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false);

    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertDontSee('App2', false)
        ->assertDontSee('/data2', false);
});

test('server accordion: clicking a server header opens it while others stay closed', function (): void {
    $user = User::factory()->create();
    $server1 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Beta Server']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'App1']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'App2']);

    $item1 = StorageItem::factory()->forApplication($app1, 'vol1', '/data1')
        ->create(['server_id' => $server1->id]);
    $item2 = StorageItem::factory()->forApplication($app2, 'vol2', '/data2')
        ->create(['server_id' => $server2->id]);

    Classification::factory()->create(['storage_item_id' => $item1->id, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);
    Classification::factory()->create(['storage_item_id' => $item2->id, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // Click second server header
    $component->call('toggleServer', $server2->id);

    // Second server now expanded
    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertSee('App2')
        ->assertSee('/data2');

    // First server now collapsed
    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false);
});

test('server accordion: sections open and close independently', function (): void {
    $user = User::factory()->create();
    $server1 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Beta Server']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'App1']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'App2']);

    $item1 = StorageItem::factory()->forApplication($app1, 'vol1', '/data1')
        ->create(['server_id' => $server1->id]);
    $item2 = StorageItem::factory()->forApplication($app2, 'vol2', '/data2')
        ->create(['server_id' => $server2->id]);

    Classification::factory()->create(['storage_item_id' => $item1->id, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);
    Classification::factory()->create(['storage_item_id' => $item2->id, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // Open both servers independently — each toggle only affects its own section
    $component->call('toggleServer', $server1->id);
    $component->call('toggleServer', $server2->id);

    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertSee('App1')
        ->assertSee('/data1')
        ->assertSee('App2')
        ->assertSee('/data2');

    // Close server1 — server2 must remain open
    $component->call('toggleServer', $server1->id);

    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false);

    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertSee('App2')
        ->assertSee('/data2');
});

test('server accordion: filters apply only within expanded server section', function (): void {
    $user = User::factory()->create();
    $server1 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Beta Server']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'Jellyfin']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'Immich']);

    $item1 = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server1->id]);
    $item2 = StorageItem::factory()->forApplication($app2, 'immich_cache', '/cache')
        ->create(['server_id' => $server2->id]);

    Classification::factory()->create(['storage_item_id' => $item1->id, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);
    Classification::factory()->create(['storage_item_id' => $item2->id, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'reason' => 'test']);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->set('dataNatureFilters', ['derived']);

    // Nothing expanded, so nothing renders regardless of the filter
    $component->assertDontSee('Immich', false)
        ->assertDontSee('Jellyfin', false);

    // Expand server1 — filtered out, so its section shows the empty callout
    $component->call('toggleServer', $server1->id);
    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertSee('No classifications match the current filters for this server.')
        ->assertDontSee('Jellyfin', false);

    // Expand server2 — retains the matching derived item
    $component->call('toggleServer', $server2->id);
    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertSee('Immich')
        ->assertSee('/cache');

    // Server1 stays open with its empty callout
    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertSee('No classifications match the current filters for this server.');
});

test('accordion header server name is plain text, not a servers.show link', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);

    $this->actingAs($user);

    $html = Livewire::test('pages::classifications.index')->html();

    expect($html)->toContain('Alpha Server');
    expect(preg_match('/<a\b[^>]*>\s*Alpha Server\s*<\/a>/', $html))->toBe(0);
});

test('accordion header renders an explicit open-server affordance', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->assertSeeHtml('data-test="server-toggle-'.$server->id.'"', false)
        ->assertSeeHtml('data-test="open-server-'.$server->id.'"', false);
});

test('LIKELY classification with corroborating signals renders nudged confidence while tier stays LIKELY', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Cache Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/app/cache')
        ->create([
            'server_id' => $server->id,
            'file_count' => 100,
            'recently_modified_file_count' => 20,
            'cache_dir_hits' => ['cache', 'transcodes'],
        ]);

    // Base LIKELY confidence 60 (pattern only), nudged +10 = 70 (both signals)
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::LIKELY,
        'confidence' => 60,
        'reason' => 'LIKELY via heuristic pattern: cache',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('TestApp')
        ->assertSee('/app/cache')
        ->assertSee('Derived')
        ->assertSee('Likely')
        ->assertSee('70%')  // 60 + 10 nudge (both cache_dir_hits and file-count pair)
        ->assertSee('LIKELY via heuristic pattern: cache');
});

test('LIKELY classification with only cache_dir_hits renders +5 nudged confidence', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Cache Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/var/tmp')
        ->create([
            'server_id' => $server->id,
            'cache_dir_hits' => ['tmp'],
        ]);

    // Base LIKELY confidence 65 (tmpfs would be 65, pattern-only is 60; let's use pattern-only tmp)
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::LIKELY,
        'confidence' => 60,
        'reason' => 'LIKELY via heuristic pattern: tmp',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('TestApp')
        ->assertSee('/var/tmp')
        ->assertSee('Derived')
        ->assertSee('Likely')
        ->assertSee('65%')  // 60 + 5 nudge (cache_dir_hits only)
        ->assertSee('LIKELY via heuristic pattern: tmp');
});

test('LIKELY classification with only file-count pair renders +5 nudged confidence', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Cache Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/home/user/.cache')
        ->create([
            'server_id' => $server->id,
            'file_count' => 75,
            'recently_modified_file_count' => 15,
        ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::LIKELY,
        'confidence' => 60,
        'reason' => 'LIKELY via heuristic pattern: .cache',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('TestApp')
        ->assertSee('/home/user/.cache')
        ->assertSee('Derived')
        ->assertSee('Likely')
        ->assertSee('65%')  // 60 + 5 nudge (file-count pair only)
        ->assertSee('LIKELY via heuristic pattern: .cache');
});

test('LIKELY classification at 75 base confidence stays 75 with corroboration (cap)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Cache Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);
    $item = StorageItem::factory()->forApplication($application, 'cache_volume', '/app/cache')
        ->create([
            'server_id' => $server->id,
            'file_count' => 100,
            'recently_modified_file_count' => 20,
            'cache_dir_hits' => ['cache'],
        ]);

    // Base LIKELY confidence 75 (pattern + tmpfs), already at cap
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::LIKELY,
        'confidence' => 75,
        'reason' => 'LIKELY via heuristic pattern: cache; tmpfs mount type',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('TestApp')
        ->assertSee('/app/cache')
        ->assertSee('Derived')
        ->assertSee('Likely')
        ->assertSee('75%')  // capped at 75
        ->assertSee('LIKELY via heuristic pattern: cache; tmpfs mount type');
});

test('CONFIDENT classification is never nudged by corroborating signals', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'App Host']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create([
            'server_id' => $server->id,
            'file_count' => 100,
            'recently_modified_file_count' => 20,
            'cache_dir_hits' => ['cache', 'transcodes'],
        ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'confidence' => 98,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache*',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Jellyfin')
        ->assertSee('/cache/transcodes')
        ->assertSee('Derived')
        ->assertSee('Confident')
        ->assertSee('98%')  // unchanged, CONFIDENT is never touched
        ->assertSee('CONFIDENT via curated rule: jellyfin:/cache*');
});

test('resolution log renders user corrections with all audit fields, newest first', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Ubuntu 24.04 LTS']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin', 'name' => 'Jellyfin']);
    $item1 = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create([
            'server_id' => $server->id,
            'size_bytes' => 10_000_000_000,
            'mount_type' => MountType::BIND,
        ]);
    $item2 = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create([
            'server_id' => $server->id,
            'size_bytes' => 500_000_000,
            'mount_type' => null,
        ]);
    $classification1 = Classification::factory()->unresolved()->create(['storage_item_id' => $item1->id]);
    $classification2 = Classification::factory()->likely()->create(['storage_item_id' => $item2->id]);

    // Create two corrections: older one first, newer one second
    $olderCorrection = UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification1->id,
        'size_bytes' => 10_000_000_000,
        'mount_type' => MountType::BIND,
        'host_os' => 'Ubuntu 24.04 LTS',
        'host_application' => 'Jellyfin',
        'created_at' => now()->subDay(),
    ]);
    $newerCorrection = UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'jellyfin:/config',
        'data_nature' => DataNature::REGENERATABLE,
        'original_tier' => Tier::LIKELY,
        'source_classification_resolution_id' => $classification2->id,
        'size_bytes' => 500_000_000,
        'mount_type' => null,
        'host_os' => 'Ubuntu 24.04 LTS',
        'host_application' => 'Jellyfin',
        'created_at' => now(),
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->assertSee('Resolution log')
        ->assertSee('feeds curated-rule growth')
        ->assertDontSee('promote-to-rule arrives separately')
        ->assertSee($newerCorrection->path_signature)
        ->assertSee($olderCorrection->path_signature)
        ->assertSee('Persistent')
        ->assertSee('Regeneratable')
        ->assertSee('Unknown')
        ->assertSee('Likely')
        ->assertSee('9 GB')  // 10_000_000_000 bytes humanized
        ->assertSee('477 MB')  // 500_000_000 bytes humanized
        ->assertSee('Bind')
        ->assertSee('—')  // null mount_type rendered as —
        ->assertSee('Ubuntu 24.04 LTS')
        ->assertSee('Jellyfin')
        // Newest first: jellyfin:/config should appear before jellyfin:/cache/transcodes
        ->assertSeeInOrder(['jellyfin:/config', 'jellyfin:/cache/transcodes']);
});

test('resolution log shows empty state when user has no corrections', function (): void {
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
        ->assertSee('Resolution log')
        ->assertSee('No corrections yet')
        ->assertSee('Resolve an UNKNOWN classification');
});

test('resolution log shows promote-to-rule button for correction with resolvable chain', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Ubuntu 24.04 LTS']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin', 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create([
            'server_id' => $server->id,
            'size_bytes' => 10_000_000_000,
            'mount_type' => MountType::BIND,
        ]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $correction = UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
        'size_bytes' => 10_000_000_000,
        'mount_type' => MountType::BIND,
        'host_os' => 'Ubuntu 24.04 LTS',
        'host_application' => 'Jellyfin',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->assertSee('Resolution log')
        ->assertSee($correction->path_signature)
        ->assertSee('Review as curated rule')
        // Initial state: snippet row should be hidden
        ->assertSeeHtml('class="hidden"');

    // Toggle the snippet
    $component->call('togglePromote', $correction->id)
        ->assertSee('Hide snippet')
        // The snippet is HTML-escaped in the <pre> tag
        ->assertSeeHtml('&#039;jellyfin&#039; =&gt; [')
        ->assertSeeHtml('&#039;match&#039; =&gt; &#039;/cache/transcodes&#039;')
        ->assertSee('DataNature::PERSISTENT')
        ->assertSee('Tier::CONFIDENT')
        ->assertSeeHtml('&#039;confidence&#039; =&gt; 98')
        ->assertSeeHtml('&#039;reason&#039; =&gt; &#039;Promoted from user resolution (Unknown) for /cache/transcodes&#039;');

    // Toggle back - the snippet row should have 'hidden' class
    $component->call('togglePromote', $correction->id)
        ->assertSee('Review as curated rule')
        ->assertSeeHtml('class="hidden"');
});

test('resolution log shows empty state text for correction without resolvable chain', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/var/lib/postgresql/data']);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $correction = UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => '/var/lib/postgresql/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->assertSee('Resolution log')
        ->assertSee($correction->path_signature)
        ->assertSee('Resolve a path from a live scan to enable promotion')
        ->assertDontSee('Review as curated rule');
});

test('per-server bulk resolve control appears only when server has UNRESOLVED classifications', function (): void {
    $user = User::factory()->create();

    // Server with UNRESOLVED items
    $serverWithUnresolved = Server::factory()->create(['user_id' => $user->id, 'name' => 'Server With Unresolved']);
    $app1 = Application::factory()->create(['server_id' => $serverWithUnresolved->id, 'slug' => 'jellyfin']);
    $item1 = StorageItem::factory()->forApplication($app1, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $serverWithUnresolved->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $item1->id]);

    // Server WITHOUT UNRESOLVED items
    $serverWithoutUnresolved = Server::factory()->create(['user_id' => $user->id, 'name' => 'Server Clean']);
    $app2 = Application::factory()->create(['server_id' => $serverWithoutUnresolved->id, 'slug' => 'immich']);
    $item2 = StorageItem::factory()->forApplication($app2, 'immich_config', '/config')
        ->create(['server_id' => $serverWithoutUnresolved->id]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: immich:/config',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // Server with UNRESOLVED shows the bulk resolve button
    $component->assertSeeHtml('data-test="bulk-resolve-'.$serverWithUnresolved->id.'"', false)
        ->assertSee('Resolve 1 unresolved…');

    // Server without UNRESOLVED does NOT show the bulk resolve button
    $component->assertDontSeeHtml('data-test="bulk-resolve-'.$serverWithoutUnresolved->id.'"', false)
        ->assertDontSee('Resolve 0 unresolved…');
});

test('bulk resolve button hides after all UNRESOLVED paths are resolved via corrections', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Resolve Test Server']);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Ubuntu 24.04 LTS']);
    // Create application WITHOUT docker label so curated rules don't auto-classify
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
        'metadata' => ['labels' => []],
    ]);

    // Create 2 UNRESOLVED items
    $item1 = StorageItem::factory()->forApplication($application, 'testapp_data1', '/data1')
        ->create(['server_id' => $server->id, 'size_bytes' => 1_000_000_000, 'mount_type' => MountType::VOLUME]);
    $classification1 = Classification::factory()->unresolved()->create(['storage_item_id' => $item1->id]);

    $item2 = StorageItem::factory()->forApplication($application, 'testapp_data2', '/data2')
        ->create(['server_id' => $server->id, 'size_bytes' => 2_000_000_000, 'mount_type' => MountType::VOLUME]);
    $classification2 = Classification::factory()->unresolved()->create(['storage_item_id' => $item2->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSeeHtml('data-test="bulk-resolve-'.$server->id.'"', false)
        ->assertSee('Resolve 2 unresolved…');

    // Resolve first item via single action
    $component->call('resolveUnknown', $classification1->id, 'persistent')
        ->assertDispatched('toast-show');

    // Button should still show for remaining 1 unresolved
    $component->assertSeeHtml('data-test="bulk-resolve-'.$server->id.'"', false)
        ->assertSee('Resolve 1 unresolved…');

    // Resolve second item via single action
    $component->call('resolveUnknown', $classification2->id, 'regeneratable')
        ->assertDispatched('toast-show');

    // Button should now be hidden (all unresolved resolved)
    $component->assertDontSeeHtml('data-test="bulk-resolve-'.$server->id.'"', false)
        ->assertDontSee('Resolve 0 unresolved…');
});

test('bulk resolve writes one correction per UNRESOLVED path with original_tier=UNKNOWN and rebuilds plan', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Bulk Server']);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Ubuntu 24.04 LTS']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'jellyfin', 'name' => 'Jellyfin']);

    // Create 3 UNRESOLVED items
    $items = [];
    $classifications = [];
    foreach (['cache', 'logs', 'tmp'] as $name) {
        $item = StorageItem::factory()->forApplication($application, "jellyfin_{$name}", "/{$name}")
            ->create([
                'server_id' => $server->id,
                'size_bytes' => 1_000_000_000,
                'mount_type' => MountType::VOLUME,
            ]);
        $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);
        $items[] = $item;
        $classifications[] = $classification;
    }

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSeeHtml('data-test="bulk-resolve-'.$server->id.'"', false)
        ->call('openBulkResolveModal', $server->id)
        ->assertSee('Resolve 3 unresolved path(s)?')
        ->set('bulkResolveDataNature', 'persistent')
        ->call('bulkResolveUnresolved')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'Resolved 3 path(s) as Persistent — backup plan regenerated'))
        ->assertDontSeeHtml('data-test="bulk-resolve-'.$server->id.'"', false);

    // Assert exactly 3 corrections created
    expect(UserClassificationCorrection::where('user_id', $user->id)->count())->toBe(3);

    // Also verify reclassification happened - 3 new EXPLICIT classifications added
    expect(Classification::where('storage_item_id', $items[0]->id)->count())->toBe(2); // original + new

    foreach ($classifications as $classification) {
        $item = $classification->storageItem;
        $signature = $item->application->slug.':'.$item->mount_path;

        $correction = UserClassificationCorrection::where('user_id', $user->id)
            ->where('path_signature', $signature)
            ->first();

        expect($correction)->not->toBeNull()
            ->and($correction->data_nature)->toBe(DataNature::PERSISTENT)
            ->and($correction->original_tier)->toBe(Tier::UNKNOWN)
            ->and($correction->source_classification_resolution_id)->toBe($classification->id)
            ->and($correction->size_bytes)->toBe(1_000_000_000)
            ->and($correction->mount_type)->toBe(MountType::VOLUME)
            ->and($correction->host_os)->toBe('Ubuntu 24.04 LTS')
            ->and($correction->host_application)->toBe('Jellyfin');
    }
});

test('bulk resolve does not touch NOT_BACKABLE, CONFIDENT, LIKELY, or EXPLICIT rows on same server', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Mixed Server']);
    HostFact::factory()->create(['server_id' => $server->id, 'os' => 'Debian 12']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'testapp', 'name' => 'TestApp']);

    // 2 UNRESOLVED items (should be bulk resolved)
    $unresolvedItem1 = StorageItem::factory()->forApplication($application, 'unresolved1', '/unresolved1')
        ->create(['server_id' => $server->id, 'size_bytes' => 1_000_000_000]);
    $unresolved1 = Classification::factory()->unresolved()->create(['storage_item_id' => $unresolvedItem1->id]);

    $unresolvedItem2 = StorageItem::factory()->forApplication($application, 'unresolved2', '/unresolved2')
        ->create(['server_id' => $server->id, 'size_bytes' => 2_000_000_000]);
    $unresolved2 = Classification::factory()->unresolved()->create(['storage_item_id' => $unresolvedItem2->id]);

    // NOT_BACKABLE item (should NOT be touched)
    $notBackableItem = StorageItem::factory()->forApplication($application, 'not_backable', '/not_backable')
        ->create(['server_id' => $server->id, 'size_bytes' => 3_000_000_000]);
    Classification::factory()->create([
        'storage_item_id' => $notBackableItem->id,
        'data_nature' => DataNature::NOT_BACKABLE,
        'tier' => Tier::CONFIDENT,
        'reason' => 'NOT_BACKABLE via rule',
    ]);

    // CONFIDENT item (should NOT be touched)
    $confidentItem = StorageItem::factory()->forApplication($application, 'confident', '/confident')
        ->create(['server_id' => $server->id, 'size_bytes' => 4_000_000_000]);
    Classification::factory()->create([
        'storage_item_id' => $confidentItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule',
    ]);

    // LIKELY item (should NOT be touched)
    $likelyItem = StorageItem::factory()->forApplication($application, 'likely', '/likely')
        ->create(['server_id' => $server->id, 'size_bytes' => 5_000_000_000]);
    Classification::factory()->create([
        'storage_item_id' => $likelyItem->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::LIKELY,
        'confidence' => 65,
        'reason' => 'LIKELY via heuristic',
    ]);

    // EXPLICIT app-declared item (should NOT be touched)
    $explicitItem = StorageItem::factory()->forApplication($application, 'explicit', '/explicit')
        ->create(['server_id' => $server->id, 'size_bytes' => 6_000_000_000]);
    Classification::factory()->create([
        'storage_item_id' => $explicitItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via docker label',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Resolve 2 unresolved…')
        ->call('openBulkResolveModal', $server->id)
        ->set('bulkResolveDataNature', 'regeneratable')
        ->call('bulkResolveUnresolved')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'Resolved 2 path(s) as Regeneratable — backup plan regenerated'));

    // Assert exactly 2 corrections created (only for the UNRESOLVED items)
    expect(UserClassificationCorrection::where('user_id', $user->id)->count())->toBe(2);

    // Verify the two UNRESOLVED items got corrections
    $sig1 = 'testapp:/unresolved1';
    $sig2 = 'testapp:/unresolved2';

    expect(UserClassificationCorrection::where('user_id', $user->id)->where('path_signature', $sig1)->first())
        ->not->toBeNull()
        ->and(UserClassificationCorrection::where('user_id', $user->id)->where('path_signature', $sig2)->first())
        ->not->toBeNull();

    // Verify the other 4 items have NO corrections
    $untouchedSignatures = [
        'testapp:/not_backable',
        'testapp:/confident',
        'testapp:/likely',
        'testapp:/explicit',
    ];

    foreach ($untouchedSignatures as $sig) {
        expect(UserClassificationCorrection::where('user_id', $user->id)->where('path_signature', $sig)->first())
            ->toBeNull();
    }
});

test('bulk resolve immediately re-classifies and rebuilds plan (correctedNatures cache dropped)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []], // No docker label so correction wins
    ]);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_cache', '/cache/transcodes')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('Mark as persistent')  // UNRESOLVED actions visible
        ->call('openBulkResolveModal', $server->id)
        ->set('bulkResolveDataNature', 'derived')
        ->call('bulkResolveUnresolved')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'] ?? '', 'Resolved 1 path(s) as Derived — backup plan regenerated'))
        ->assertDontSee('Mark as persistent')  // UNRESOLVED actions gone
        ->assertSee('Derived')   // Effective nature is DERIVED
        ->assertSee('Explicit')  // Effective tier is EXPLICIT
        ->assertSee('100%');     // Confidence is 100%

    // Verify the classification row in DB now has a NEW EXPLICIT row appended
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(2); // original + new

    $freshClassification = Classification::where('storage_item_id', $item->id)->latest('id')->first();
    expect($freshClassification->data_nature)->toBe(DataNature::DERIVED)
        ->and($freshClassification->tier)->toBe(Tier::EXPLICIT)
        ->and($freshClassification->confidence)->toBe(100)
        ->and($freshClassification->reason)->toBe('EXPLICIT via personal correction: derived, originally unknown');

    // And the correction exists
    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();
    expect($correction)->not->toBeNull()
        ->and($correction->data_nature)->toBe(DataNature::DERIVED)
        ->and($correction->original_tier)->toBe(Tier::UNKNOWN);
});

test('resolving during an active scan writes the correction with scan-finish toast and does not reclassify', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Scanning Server',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);
    // Force updated_at to a recent value (within scan window)
    $server->forceFill(['updated_at' => now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS - 10)])->save();

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'It will apply when the current scan completes.'));

    // Correction should be written
    expect(UserClassificationCorrection::where('user_id', $user->id)->count())->toBe(1);

    // No new classification should be created (no reclassify during scan)
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(1);

    // No backup plan should be created
    expect(BackupPlan::where('server_id', $server->id)->count())->toBe(0);
});

test('resolving during an active scan updates existing correction with scan-finish toast', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Scanning Server',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);
    $server->forceFill(['updated_at' => now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS - 10)])->save();

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    // Pre-existing correction
    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/data',
        'data_nature' => DataNature::REGENERATABLE,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->call('resolveUnknown', $classification->id, 'persistent')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'info'
            && str_contains($params['slots']['text'] ?? '', 'Updated your correction')
            && str_contains($params['slots']['text'] ?? '', 'It will apply when the current scan completes.'));

    // Correction should be updated
    expect(UserClassificationCorrection::where('user_id', $user->id)->count())->toBe(1);
    $correction = UserClassificationCorrection::where('user_id', $user->id)->first();
    expect($correction->data_nature)->toBe(DataNature::PERSISTENT);

    // No new classification should be created
    expect(Classification::where('storage_item_id', $item->id)->count())->toBe(1);
});

test('AND across groups: dataNatureFilters = [persistent] with tierFilters = [unknown] matches nothing', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);

    $persistentItem = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->set('dataNatureFilters', ['persistent'])
        ->set('tierFilters', ['unknown'])
        ->assertDontSee('/config')
        ->assertSee('No classifications match the current filters for this server.');
});

test('clear-filters button: absent when both arrays empty, present when any checkbox is set, clears all rows on click', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);

    $persistentItem = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        // Verify button is absent when no filters are set
        ->assertDontSeeHtml('data-test="clear-filters"')
        // Set a filter and verify button appears
        ->set('dataNatureFilters', ['persistent'])
        ->assertSeeHtml('data-test="clear-filters"')
        // Clear filters via button
        ->call('clearFilters')
        ->assertDontSeeHtml('data-test="clear-filters"')
        // All rows should be visible again
        ->assertSee('/config')
        ->assertSee('Jellyfin');
});

test('clearFilters Livewire action empties both filter arrays', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $app1 = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);

    $persistentItem = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->set('dataNatureFilters', ['persistent'])
        ->assertSeeHtml('data-test="clear-filters"')
        ->call('clearFilters')
        ->assertDontSeeHtml('data-test="clear-filters"')
        ->assertSee('/config')
        ->assertSee('Jellyfin');
});

test('bulk resolve does not allow cross-user access via foreign server ID or classification IDs', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    // Owner's server with UNRESOLVED classifications
    $ownerServer = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    $ownerApp = Application::factory()->create(['server_id' => $ownerServer->id, 'slug' => 'ownerapp', 'name' => 'OwnerApp']);
    $ownerItem1 = StorageItem::factory()->forApplication($ownerApp, 'ownerapp_data1', '/owner/data1')
        ->create(['server_id' => $ownerServer->id, 'size_bytes' => 1_000_000_000]);
    $ownerClassification1 = Classification::factory()->unresolved()->create(['storage_item_id' => $ownerItem1->id]);

    $ownerItem2 = StorageItem::factory()->forApplication($ownerApp, 'ownerapp_data2', '/owner/data2')
        ->create(['server_id' => $ownerServer->id, 'size_bytes' => 2_000_000_000]);
    $ownerClassification2 = Classification::factory()->unresolved()->create(['storage_item_id' => $ownerItem2->id]);

    // Other user's own server with UNRESOLVED classifications
    $otherServer = Server::factory()->create(['user_id' => $other->id, 'name' => 'Other Server']);
    $otherApp = Application::factory()->create(['server_id' => $otherServer->id, 'slug' => 'otherapp', 'name' => 'OtherApp']);
    $otherItem1 = StorageItem::factory()->forApplication($otherApp, 'otherapp_data1', '/other/data1')
        ->create(['server_id' => $otherServer->id, 'size_bytes' => 1_000_000_000]);
    $otherClassification1 = Classification::factory()->unresolved()->create(['storage_item_id' => $otherItem1->id]);

    $this->actingAs($other);

    // VULNERABILITY: Other user authorizes their OWN server (otherServer)
    // but provides classification IDs from OWNER's server (ownerClassification1, ownerClassification2)
    $component = Livewire::test('pages::classifications.index')
        ->set('bulkResolveServerId', $otherServer->id)  // Their own server - authorization passes
        ->set('bulkResolveClassificationIds', [$ownerClassification1->id, $ownerClassification2->id])  // But owner's classification IDs!
        ->set('bulkResolveDataNature', 'persistent')
        ->call('bulkResolveUnresolved');

    // Should NOT create any corrections for owner's classifications
    expect(UserClassificationCorrection::where('user_id', $other->id)->count())->toBe(0);
    expect(UserClassificationCorrection::where('user_id', $owner->id)->count())->toBe(0);

    // Also verify the modal doesn't render foreign server data when opening with owner's server ID
    $component = Livewire::test('pages::classifications.index')
        ->call('openBulkResolveModal', $ownerServer->id);

    // The modal should not open (authorization fails on foreign server)
    $component->assertDontSee('Owner Server');
    $component->assertDontSee('/owner/data1');
    $component->assertDontSee('/owner/data2');
});

test('latest classification is read from the eager-loaded collection, never re-queried per item', function (): void {
    // AUD-11-04: the servers() loader eager-loads storageItems.classifications, so
    // resolving the latest classification per item must reuse those rows instead of
    // issuing a fresh `latest('id')` query inside each nested loop.
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);

    for ($i = 0; $i < 5; $i++) {
        $item = StorageItem::factory()
            ->forApplication($application, 'vol_'.$i, '/data/'.$i)
            ->create(['server_id' => $server->id]);

        Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
            'reason' => 'CONFIDENT via curated rule: test',
        ]);
    }

    $this->actingAs($user);

    DB::enableQueryLog();

    Livewire::test('pages::classifications.index')
        ->call('toggleServer', $server->id)
        ->assertSee('/data/0')
        ->assertSee('/data/4');

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $classificationQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "classifications"'),
    ));

    // The loader's single batched eager-load query (WHERE ... IN (...)) is present...
    expect($classificationQueries)->not->toBeEmpty();

    // ...and no loop fell back to a per-item lookup (the old latestClassificationFor() shape).
    foreach ($classificationQueries as $query) {
        expect($query['query'])->not->toContain('"classifications"."storage_item_id" = ');
    }
});
