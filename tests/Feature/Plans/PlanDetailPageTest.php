<?php

use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\PlanFinalization;
use Livewire\Livewire;

/**
 * Parse rendered Livewire HTML into an XPath handle for DOM-level assertions.
 */
function planDetailPageXPath(string $html): DOMXPath
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    return new DOMXPath($dom);
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->otherUser = User::factory()->create();
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id]);
});

test('plan detail page renders plan item mount path and application name for a server with a finalized plan', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('/config')
        ->assertSee('Jellyfin');
});

test('another user cannot access the plan detail page (403)', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $this->actingAs($this->otherUser);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertForbidden();
});

test('server with no backup plan renders the no-plan callout text and no items table rows', function (): void {
    // Set connection status to 'pending' to match the "Not scanned yet" callout
    $this->server->update(['connection_status' => ServerConnectionStatus::PENDING]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Not scanned yet')
        ->assertDontSee('data-test="items-table"', false);
});

test('servers.show renders an anchor to servers.plan with data-test="view-plan"', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::servers.show', ['server' => $this->server])
        ->assertSee('data-test="view-plan"', false)
        ->assertSee(route('servers.plan', $this->server), false);
});

test('the plan items table renders as a horizontally scrollable region', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    assertScrollRegion($html, 'Plan items', 'min-w-[48rem]');

    // The trailing Actions cell pins to the right edge so the skip/unskip
    // decision stays reachable while the table scrolls horizontally.
    $actionsCell = planDetailPageXPath($html)
        ->query('//table[@data-flux-table]//tr[@data-flux-row]/td[last()]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('plan page renders the stale group under a Stale heading while the built plan excludes stale mounts', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $staleItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_stale', '/config-stale')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => 1073741824,
            'is_stale' => true,
            'stale_since' => now()->subDays(3),
        ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    // The built plan artifact never contains the stale mount.
    expect($plan->items()->where('storage_item_id', $staleItem->id)->exists())->toBeFalse();

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();
    $xpath = planDetailPageXPath($html);

    $heading = $xpath->query('//*[@data-test="stale-heading"]')->item(0);
    expect($heading)->not()->toBeNull();
    expect($heading->getAttribute('class'))->toContain('bg-zinc-50');
    expect($heading->getAttribute('class'))->toContain('dark:bg-zinc-800/50');

    $staleRows = $xpath->query('//tr[@data-test="stale-item"]');
    expect($staleRows->length)->toBe(1);

    $staleRow = $staleRows->item(0);
    expect($staleRow->textContent)->toContain('/config-stale');

    // The stale row carries the amber Stale badge treatment (storage-item staleness mapping).
    expect($staleRow->ownerDocument->saveHTML($staleRow))->toContain('bg-amber-400/25');

    // The reason copy renders exactly once per stale row.
    expect(substr_count($html, 'mount no longer exists — not part of the plan'))->toBe(1);

    // No rendered plan item row carries the stale mount path.
    expect($xpath->query('//tr[contains(., "/config-stale") and not(@data-test="stale-item")]')->length)->toBe(0);
});

test('plan page stale group hides an archived application item but keeps a non-archived one', function (): void {
    $archivedApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'archived',
        'name' => 'ArchivedApp',
        'archived_at' => now(),
    ]);

    $activeApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'active',
        'name' => 'ActiveApp',
        'archived_at' => null,
    ]);

    $archivedStaleItem = StorageItem::factory()->forApplication($archivedApp, 'archived_stale', '/archived-stale')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => 1073741824,
            'is_stale' => true,
            'stale_since' => now()->subDays(3),
        ]);

    $activeStaleItem = StorageItem::factory()->forApplication($activeApp, 'active_stale', '/active-stale')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => 1073741824,
            'is_stale' => true,
            'stale_since' => now()->subDays(3),
        ]);

    // Also need a non-stale item with classification to have a valid plan
    $configItem = StorageItem::factory()->forApplication($activeApp, 'active_config', '/active-config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: active:/active-config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();
    $xpath = planDetailPageXPath($html);

    $staleRows = $xpath->query('//tr[@data-test="stale-item"]');
    // Only the active app's stale item should appear (archived app's stale item is filtered out)
    expect($staleRows->length)->toBe(1);

    $staleRow = $staleRows->item(0);
    expect($staleRow->textContent)->toContain('/active-stale');
    expect($staleRow->textContent)->not->toContain('/archived-stale');
});
