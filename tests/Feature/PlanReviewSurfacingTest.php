<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('REVIEW items surface in an amber callout distinct from blocking', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page shows review-items callout with the mount path
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-items"', false)
        ->assertSee('/media')
        ->assertDontSee('data-test="blocking-items"', false)
        ->assertSee('data-test="finalize-plan-'.$plan->id.'"', false);
});

test('REVIEW and ASK coexist - both callouts render, finalize blocked', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page shows BOTH review-items AND blocking-items callouts
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-items"', false)
        ->assertSee('/media')
        ->assertSee('data-test="blocking-items"', false)
        ->assertSee('/data/custom')
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Livewire action does not finalize (catches PlanBlockedException)
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', variant: 'error');

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull()
        ->and($plan->blocked_reason)->not->toBeNull();
});

test('REVIEW callout caps at 5 with +N more', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $items = [];
    for ($i = 1; $i <= 7; $i++) {
        $item = StorageItem::factory()->forApplication($jellyfin, "jellyfin_review_$i", "/review/path$i")
            ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

        Classification::factory()->state(fn (array $attributes) => [
            'data_nature' => DataNature::REGENERATABLE,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => "CONFIDENT via curated rule: jellyfin:/review/path$i",
        ])->create(['storage_item_id' => $item->id]);

        $items[] = $item;
    }

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Callout lists the first 5 paths joined and shows +2 more
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-items"', false)
        ->assertSee('/review/path1, /review/path2, /review/path3, /review/path4, /review/path5')
        ->assertSee('+2 more');
});

test('REVIEW callout lists the first 5 by ascending id when creation order differs', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Reverse creation order: /review/path7 gets the lowest id, /review/path1 the highest.
    for ($i = 7; $i >= 1; $i--) {
        $item = StorageItem::factory()->forApplication($jellyfin, "jellyfin_review_$i", "/review/path$i")
            ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

        Classification::factory()->state(fn (array $attributes) => [
            'data_nature' => DataNature::REGENERATABLE,
            'tier' => Tier::CONFIDENT,
            'confidence' => 95,
            'reason' => "CONFIDENT via curated rule: jellyfin:/review/path$i",
        ])->create(['storage_item_id' => $item->id]);
    }

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-items"', false)
        ->assertSee('/review/path7, /review/path6, /review/path5, /review/path4, /review/path3')
        ->assertSee('+2 more');
});

test('Table rows: REVIEW marker present, ASK row distinct', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // REVIEW row carries the marker, ASK row does not
    $reviewItem = $plan->items->where('policy', Policy::REVIEW)->first();
    $askItem = $plan->items->where('policy', Policy::ASK)->first();

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-row-'.$reviewItem->id.'"', false)
        ->assertDontSee('data-test="review-row-'.$askItem->id.'"', false);
});

test('No review callout when plan has none', function (): void {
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

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertDontSee('data-test="review-items"', false);
});

test('plan items surface the source classification that produced their policy', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $item = $plan->items->firstWhere('storage_item_id', $mediaItem->id);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="item-classification-'.$item->id.'"', false)
        // path_signature + data_nature + tier — the provenance behind the policy.
        ->assertSee('jellyfin:/media')
        ->assertSee('Regeneratable')
        ->assertSee('Confident');
});

test('classification provenance is eager-loaded rather than queried per item', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    foreach (range(1, 3) as $i) {
        $item = StorageItem::factory()->forApplication($jellyfin, "jellyfin_vol$i", "/data$i")
            ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

        Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);
    }

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    DB::enableQueryLog();

    Livewire::test('pages::servers.plan', ['server' => $this->server]);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $singletonClassificationQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "classifications"')
            && str_contains($query['query'], '"classifications"."id" = '),
    ));

    $batchedClassificationQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "classifications"')
            && str_contains($query['query'], '"classifications"."id" in '),
    ));

    // One batched IN query for every item's classification; no singleton per-item lookup.
    expect($singletonClassificationQueries)->toBeEmpty()
        ->and($batchedClassificationQueries)->not->toBeEmpty();
});

test('Review callout persists on finalized plans', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Pre-finalize the plan
    $plan->update(['finalized_at' => now()]);

    // Finalized plan still renders review-items callout
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="review-items"', false)
        ->assertSee('/media')
        ->assertSee('Finalized');
});
