<?php

use App\Enums\DataNature;
use App\Enums\MountType;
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
 * Classifications index list page tests.
 * The index is now a server list table linking to servers.classifications detail pages.
 */
test('classifications index list shows one row per server with correct classification links', function (): void {
    $user = User::factory()->create();

    $server1 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server', 'hostname' => 'alpha.example.com']);
    $server2 = Server::factory()->create(['user_id' => $user->id, 'name' => 'Beta Server', 'hostname' => 'beta.example.com']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'Jellyfin']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'Immich']);

    $item1 = StorageItem::factory()->forApplication($app1, 'jellyfin_config', '/config')
        ->create(['server_id' => $server1->id]);
    $item2 = StorageItem::factory()->forApplication($app2, 'immich_config', '/config')
        ->create(['server_id' => $server2->id]);

    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule: immich:/config',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // Assert two server rows rendered
    $component->assertSee('Alpha Server')
        ->assertSee('Beta Server')
        ->assertSee('alpha.example.com')
        ->assertSee('beta.example.com');

    // Assert classification links have correct hrefs
    $component->assertSeeHtml('data-test="classification-link-'.$server1->id.'"', false)
        ->assertSeeHtml('href="'.route('servers.classifications', $server1).'"', false)
        ->assertSeeHtml('data-test="classification-link-'.$server2->id.'"', false)
        ->assertSeeHtml('href="'.route('servers.classifications', $server2).'"', false);
});

test('classifications index list contains no accordion markup', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);
    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);
    $item = StorageItem::factory()->forApplication($application, 'test_volume', '/data')
        ->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'reason' => 'CONFIDENT via curated rule',
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // No accordion toggle or section markup should exist
    $component->assertDontSeeHtml('data-test="server-toggle-'.$server->id.'"', false)
        ->assertDontSeeHtml('data-test="server-section-'.$server->id.'"', false);
});

test('classifications index list shows unresolved count and link for server with UNKNOWN classifications', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Unresolved Server']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'custom-app']);
    $item = StorageItem::factory()->forApplication($application, 'unknown_volume', '/unknown')
        ->create(['server_id' => $server->id]);
    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');

    // Assert unresolved count is 1
    $component->assertSeeHtml('data-test="unresolved-count-'.$server->id.'"', false)
        ->assertSee('1');

    // Assert unresolved link points to servers.classifications
    $component->assertSeeHtml('data-test="unresolved-link-'.$server->id.'"', false)
        ->assertSeeHtml('href="'.route('servers.classifications', $server).'"', false);
});

test('classifications index list still renders resolution log section with user corrections', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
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

    $component = Livewire::test('pages::classifications.index');

    // Resolution log section should still render
    $component->assertSee('Resolution log')
        ->assertSee('feeds curated-rule growth')
        ->assertSee($correction->path_signature)
        ->assertSee('Persistent')
        ->assertSee('Unknown')
        ->assertSee('9.31 GB')
        ->assertSee('Bind')
        ->assertSee('Ubuntu 24.04 LTS')
        ->assertSee('Jellyfin');
});

test('classifications index list shows empty state when user has no servers', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('classifications.index'))
        ->assertOk()
        ->assertSee('No classification results yet')
        ->assertSee('Add a server')
        ->assertSeeHtml('data-test="add-first-server"');
});

it('renders the servers and resolution log tables as horizontally scrollable', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Alpha Server']);

    UserClassificationCorrection::factory()->create(['user_id' => $user->id]);

    $html = Livewire::test('pages::classifications.index')->html();

    assertScrollRegion($html, 'Servers', 'min-w-[48rem]');
    assertScrollRegion($html, 'Resolution log', 'min-w-[64rem]');

    expect(substr_count($html, 'overflow-x-auto'))->toBeGreaterThanOrEqual(2);

    // The trailing Actions cell pins to the right edge so the row's action stays
    // reachable while the table scrolls horizontally.
    $actionsCell = tableDom($html)
        ->query('//td[@data-test="last-classified-'.$server->id.'"]/following-sibling::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');

    // The Resolution log's trailing Promote cell pins to the right edge too.
    $promoteCell = tableDom($html)
        ->query('(//*[@aria-label="Resolution log"]//tr[@data-flux-row])[1]/td[last()]')
        ->item(0);

    expect($promoteCell)->not->toBeNull()
        ->and($promoteCell->getAttribute('class'))->toContain('last:sticky');
});

test('classifications index list counts an unresolved path with a user correction as resolved', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Apps Server']);
    $application = Application::factory()->create(['server_id' => $server->id, 'slug' => 'babble']);
    $item = StorageItem::factory()->forApplication($application, 'babble_data', '/opt/app/data')
        ->create(['server_id' => $server->id]);

    $classification = Classification::factory()->unresolved()->create(['storage_item_id' => $item->id]);

    // The correction is written with the app-slug signature that
    // PathSignatureBuilder::forItem resolves from the LOADED storage item.
    UserClassificationCorrection::create([
        'user_id' => $user->id,
        'path_signature' => 'babble:/opt/app/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => $classification->id,
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::classifications.index');
    $html = $component->html();

    // The per-server counter must treat the corrected path as resolved, exactly
    // like the server page's own counter.
    $countCell = tableDom($html)
        ->query('//*[@data-test="unresolved-count-'.$server->id.'"]')
        ->item(0);

    expect($countCell)->not->toBeNull()
        ->and(trim($countCell->textContent))->toBe('0');

    // The link only renders when the count is greater than zero.
    $component->assertDontSeeHtml('data-test="unresolved-link-'.$server->id.'"', false);
});
