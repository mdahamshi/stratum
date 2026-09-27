<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\BackupPolicyResolver;
use App\Services\SharedMountPolicyResolver;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('builds a plan with items for each policy bucket', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->derived()->create([
        'storage_item_id' => $cacheItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache',
    ]);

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

    expect($plan)->toBeInstanceOf(BackupPlan::class)
        ->and($plan->server_id)->toBe($this->server->id)
        ->and($plan->items)->toHaveCount(4);

    $configPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $configItem->id)
        ->firstOrFail();

    expect($configPlanItem->policy)->toBe(Policy::REQUIRED)
        ->and($configPlanItem->included)->toBeTrue()
        ->and($configPlanItem->size_bytes)->toBe(10737418240)
        ->and($configPlanItem->classification_id)->not->toBeNull()
        ->and($configPlanItem->reason)->toBe('Jellyfin /config — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/config');

    $cachePlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $cacheItem->id)
        ->firstOrFail();

    expect($cachePlanItem->policy)->toBe(Policy::EXCLUDE)
        ->and($cachePlanItem->included)->toBeFalse()
        ->and($cachePlanItem->size_bytes)->toBe(5368709120)
        ->and($cachePlanItem->classification_id)->not->toBeNull()
        ->and($cachePlanItem->reason)->toBe('Jellyfin /cache — DERIVED / CONFIDENT — CONFIDENT via curated rule: jellyfin:/cache');

    $mediaPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $mediaItem->id)
        ->firstOrFail();

    expect($mediaPlanItem->policy)->toBe(Policy::REVIEW)
        ->and($mediaPlanItem->included)->toBeTrue()
        ->and($mediaPlanItem->size_bytes)->toBe(21474836480)
        ->and($mediaPlanItem->classification_id)->not->toBeNull()
        ->and($mediaPlanItem->reason)->toBe('Jellyfin /media — REGENERATABLE / CONFIDENT — CONFIDENT via curated rule: jellyfin:/media');

    $unknownPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $unknownItem->id)
        ->firstOrFail();

    expect($unknownPlanItem->policy)->toBe(Policy::ASK)
        ->and($unknownPlanItem->included)->toBeFalse()
        ->and($unknownPlanItem->size_bytes)->toBe(1073741824)
        ->and($unknownPlanItem->classification_id)->not->toBeNull()
        ->and($unknownPlanItem->reason)->toBe('Jellyfin /data/custom — UNRESOLVED / UNKNOWN — UNKNOWN: no signal matched');
});

test('reason template exact match for Jellyfin-style fixture', function (): void {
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

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $configItem->id)
        ->firstOrFail();

    expect($planItem->reason)->toBe('Jellyfin /config — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/config');
});

test('skips stale items and unclassified items, includes the rest', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $includedItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240, 'is_stale' => false]);

    $staleItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120, 'is_stale' => true]);

    $unclassifiedItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480, 'is_stale' => false]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $includedItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    expect($plan->items)->toHaveCount(1)
        ->and($plan->items->first()->storage_item_id)->toBe($includedItem->id);
});

test('aggregates required/excluded/review/unknown/total bucket sums correct across mixed items', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]); // 10 GB

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]); // 5 GB

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]); // 20 GB

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]); // 1 GB

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
    ]);

    Classification::factory()->derived()->create([
        'storage_item_id' => $cacheItem->id,
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    expect($plan->total_size_bytes)->toBe(38654705664) // 10 + 5 + 20 + 1 GB
        ->and($plan->required_size_bytes)->toBe(10737418240)
        ->and($plan->excluded_size_bytes)->toBe(5368709120)
        ->and($plan->review_size_bytes)->toBe(21474836480)
        ->and($plan->unknown_size_bytes)->toBe(1073741824);
});

test('plan linkage: builds twice → second plan previous_plan_id = first plan id', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
    ]);

    $firstPlan = app(BackupPlanBuilder::class)->build($this->server);

    expect($firstPlan->previous_plan_id)->toBeNull();

    $secondPlan = app(BackupPlanBuilder::class)->build($this->server);

    expect($secondPlan->previous_plan_id)->toBe($firstPlan->id);
});

test('idempotent + transactional: on a simulated failure mid-build nothing is persisted', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
    ]);

    $planCountBefore = BackupPlan::count();
    $itemCountBefore = BackupPlanItem::count();

    $resolver = new BackupPolicyResolver;

    $builder = new class($resolver, new SharedMountPolicyResolver) extends BackupPlanBuilder
    {
        public function __construct(BackupPolicyResolver $resolver, SharedMountPolicyResolver $sharedMounts)
        {
            parent::__construct($resolver, $sharedMounts);
        }

        protected function includedFromPolicy(Policy $policy): bool
        {
            throw new RuntimeException('Simulated failure mid-build');
        }
    };

    try {
        $builder->build($this->server);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('Simulated failure mid-build');
    }

    expect(BackupPlan::count())->toBe($planCountBefore)
        ->and(BackupPlanItem::count())->toBe($itemCountBefore);
});

test('empty server → plan with 0 items and 0 buckets', function (): void {
    $plan = app(BackupPlanBuilder::class)->build($this->server);

    expect($plan->items)->toHaveCount(0)
        ->and($plan->total_size_bytes)->toBe(0)
        ->and($plan->required_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(0)
        ->and($plan->review_size_bytes)->toBe(0)
        ->and($plan->unknown_size_bytes)->toBe(0);
});

test('items with null size_bytes count 0 toward buckets', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $itemWithSize = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $itemWithoutSize = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => null]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $itemWithSize->id,
    ]);

    Classification::factory()->derived()->create([
        'storage_item_id' => $itemWithoutSize->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    expect($plan->total_size_bytes)->toBe(10737418240)
        ->and($plan->required_size_bytes)->toBe(10737418240)
        ->and($plan->excluded_size_bytes)->toBe(0);
});

test('uses latest classification per item, not an older run row', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->derived()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/cache',
    ]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::REQUIRED)
        ->and($planItem->reason)->toBe('Jellyfin /config — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/config');
});

test('nested item under included parent gets excluded with covered-by-parent reason', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $parentItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_parent', '/srv/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $childItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_child', '/srv/data/db')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $parentItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/srv/data',
    ]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $childItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/srv/data/db',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    $parentPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $parentItem->id)->firstOrFail();
    $childPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $childItem->id)->firstOrFail();

    expect($parentPlanItem->policy)->toBe(Policy::REQUIRED)
        ->and($parentPlanItem->included)->toBeTrue()
        ->and($parentPlanItem->size_bytes)->toBe(10737418240);

    expect($childPlanItem->policy)->toBe(Policy::REQUIRED)
        ->and($childPlanItem->included)->toBeFalse()
        ->and($childPlanItem->size_bytes)->toBe(5368709120)
        ->and($childPlanItem->reason)->toBe(
            'Jellyfin /srv/data/db — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/srv/data/db — covered by parent /srv/data'
        );

    expect($plan->total_size_bytes)->toBe(16106127360)
        ->and($plan->required_size_bytes)->toBe(10737418240)
        ->and($plan->excluded_size_bytes)->toBe(5368709120)
        ->and($plan->review_size_bytes)->toBe(0)
        ->and($plan->unknown_size_bytes)->toBe(0);
});
