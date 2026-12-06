<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;

/**
 * Resolution log tests - these remain on the classifications index page.
 * The classification index is now a server list; detail pages moved to
 * servers.classifications.
 */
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
        ->assertSee('9.31 GB')  // 10_000_000_000 bytes humanized
        ->assertSee('476.84 MB')  // 500_000_000 bytes humanized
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
        // The snippet is rendered in a <pre> tag; assertSee handles decoded entities
        ->assertSee("'jellyfin' => [")
        ->assertSee("'match' => '/cache/transcodes'")
        ->assertSee('DataNature::PERSISTENT')
        ->assertSee('Tier::CONFIDENT')
        ->assertSee("'confidence' => 98")
        ->assertSee("'reason' => 'Promoted from user resolution (Unknown) for /cache/transcodes'");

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

    $html = Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->set('tierFilters', ['unknown'])
        ->assertSee('Postgres')
        ->assertSee('/var/lib/postgresql/data')
        ->assertSee('Unresolved')
        ->assertSee('Unknown')
        ->assertDontSee('Jellyfin')
        ->assertDontSee('/config');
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->set('dataNatureFilters', ['derived'])
        ->assertSee('/cache/transcodes')
        ->assertDontSee('/config');

    // Also test tierFilter=explicit shows the resolved item
    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->set('tierFilters', ['explicit'])
        ->assertSee('/cache/transcodes')
        ->assertDontSee('/config');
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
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

    Livewire::test('pages::servers.classifications', ['server' => $server])
        ->set('dataNatureFilters', ['persistent'])
        ->assertSeeHtml('data-test="clear-filters"')
        ->call('clearFilters')
        ->assertDontSeeHtml('data-test="clear-filters"')
        ->assertSee('/config')
        ->assertSee('Jellyfin');
});

test('the classifications table renders as a horizontally scrollable region', function (): void {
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

    $html = Livewire::test('pages::servers.classifications', ['server' => $server])->html();

    assertScrollRegion($html, 'Classifications', 'min-w-[56rem]');

    // The trailing Resolution cell pins to the right edge so the classify
    // actions stay reachable while the table scrolls horizontally.
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//*[@data-test="confident-disagree"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('bulk resolve modal is responsive on mobile and its unresolved list is a labelled scroll region', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    $item = StorageItem::factory()->forApplication($application, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.classifications', ['server' => $server])
        ->call('openBulkResolveModal')
        ->assertSet('showBulkResolveModal', true)
        ->html();

    $modalHtml = modalSegment($html, 'bulk-resolve');

    preg_match('/<dialog[^>]*data-modal="bulk-resolve"[^>]*>/', $html, $modalMatches);
    $modalTag = $modalMatches[0] ?? '';
    expect($modalTag)->toContain('max-w-2xl')
        ->toContain('max-h-[85svh]')
        ->toContain('w-[calc(100vw-2rem)]');

    preg_match('/<div[^>]*aria-label="Unresolved paths"[^>]*>/', $modalHtml, $listMatches);
    $listTag = $listMatches[0] ?? '';
    expect($listTag)->toContain('max-h-[40svh]')
        ->toContain('sm:max-h-96')
        ->toContain('overflow-y-auto')
        ->toContain('tabindex="0"')
        ->toContain('role="region"')
        ->toContain('aria-label="Unresolved paths"');
});
