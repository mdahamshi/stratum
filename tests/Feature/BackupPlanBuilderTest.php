<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Exceptions\PlanBlockedException;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\BackupExclusionResolver;
use App\Services\BackupPlanBuilder;
use App\Services\BackupPolicyResolver;
use App\Services\ClassificationRunner;
use App\Services\PlanFinalization;
use App\Services\SharedMountPolicyResolver;
use Carbon\Carbon;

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

test('rebuild supersedes the previous plan: the older plan loses its schedule', function (): void {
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

    $secondPlan = app(BackupPlanBuilder::class)->build($this->server);

    // The rebuild supersedes the older plan's schedule, so the scheduler can
    // never fire a nightly run against a plan set the user already replaced.
    // The NEW plan keeps the column default — a fresh plan stays schedulable.
    expect($firstPlan->refresh()->schedule_enabled)->toBeFalse()
        ->and($secondPlan->refresh()->schedule_enabled)->toBeTrue();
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

    $builder = new class($resolver, new SharedMountPolicyResolver, new BackupExclusionResolver) extends BackupPlanBuilder
    {
        public function __construct(BackupPolicyResolver $resolver, SharedMountPolicyResolver $sharedMounts, BackupExclusionResolver $exclusionResolver)
        {
            parent::__construct($resolver, $sharedMounts, $exclusionResolver);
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

test('non-stale StorageItem with no Classification row blocks the plan', function (): void {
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

    // Plan should have 1 item (only the includedItem, unclassified item is skipped)
    expect($plan->items)->toHaveCount(1)
        ->and($plan->items->first()->storage_item_id)->toBe($includedItem->id);

    // Plan should be blocked due to unclassified item
    $plan->refresh();
    expect($plan->blocked_reason)->not->toBeNull();
    expect($plan->blocked_reason)->toContain('Blocked by 1 unclassified path(s): /media');

    // Verify the specific format matches the blocked_reason pattern
    expect($plan->blocked_reason)->toBe('Blocked by 1 unclassified path(s): /media');

    // Verify the plan cannot be finalized
    $finalization = app(PlanFinalization::class);
    expect($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->not->toBeNull();
    expect($plan->finalized_at)->toBeNull();
    expect(fn () => $finalization->finalize($plan))->toThrow(PlanBlockedException::class);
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
        ->create(['server_id' => $this->server->id, 'host_path' => '/srv/data', 'size_bytes' => 10737418240]);

    $childItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_child', '/srv/data/db')
        ->create(['server_id' => $this->server->id, 'host_path' => '/srv/data/db', 'size_bytes' => 5368709120]);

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

test('equal container mount paths across apps never nest (plan-17 regression: Redis /data must not cover Immich /data)', function (): void {
    $redis = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'redis',
        'name' => 'Redis',
    ]);

    $immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);

    // Same container-internal mount_path, UNRELATED host sources — the exact
    // plan-17 shape: Redis /data (5KB volume-data bind) "covered" Immich
    // /data (378GB of photos) because the old dedupe matched mount_path.
    $redisItem = StorageItem::factory()->forApplication($redis, 'redis_data', '/data')
        ->create(['server_id' => $this->server->id, 'host_path' => '/srv/redis-data', 'size_bytes' => 5242880]);

    $immichItem = StorageItem::factory()->forApplication($immich, 'immich_data', '/data')
        ->create(['server_id' => $this->server->id, 'host_path' => '/srv/immich-data', 'size_bytes' => 405_713_054_720]);

    Classification::factory()->persistent()->create(['storage_item_id' => $redisItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $immichItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $redisPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $redisItem->id)->firstOrFail();
    $immichPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $immichItem->id)->firstOrFail();

    // Both included: identity (host bind source), not mount_path, decides.
    expect($redisPlanItem->included)->toBeTrue()
        ->and($redisPlanItem->reason)->not->toContain('covered by parent')
        ->and($immichPlanItem->included)->toBeTrue()
        ->and($immichPlanItem->reason)->not->toContain('covered by parent');

    $plan->refresh();
    expect($plan->required_size_bytes)->toBe(405_713_054_720 + 5242880)
        ->and($plan->excluded_size_bytes)->toBe(0);
});

test('one dataset bound into two apps yields ONE included unit counted once', function (): void {
    $immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // The same host dataset bind-mounted into two containers — in-VM mount
    // paths differ (arbitrary), the bind source is the identity.
    $immichItem = StorageItem::factory()->forApplication($immich, 'immich_photos', '/data')
        ->create(['server_id' => $this->server->id, 'host_path' => '/mnt/tank/photos', 'size_bytes' => 405_713_054_720]);

    $jellyfinItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_photos', '/mnt_server/data/photos')
        ->create(['server_id' => $this->server->id, 'host_path' => '/mnt/tank/photos', 'size_bytes' => 405_713_054_720]);

    Classification::factory()->persistent()->create(['storage_item_id' => $immichItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $jellyfinItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $immichPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $immichItem->id)->firstOrFail();
    $jellyfinPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $jellyfinItem->id)->firstOrFail();

    $includedCount = collect([$immichPlanItem, $jellyfinPlanItem])->filter(fn ($i) => $i->included)->count();

    // Equal sizes → the tie-break (lowest item id) elects the unit; the other
    // bind annotates it and is never a second included row.
    expect($includedCount)->toBe(1)
        ->and($immichPlanItem->included)->toBeTrue()
        ->and($jellyfinPlanItem->included)->toBeFalse()
        ->and($jellyfinPlanItem->reason)->toEndWith('— covered by parent /mnt/tank/photos');

    // Counted ONCE: the covered duplicate rides in the Excluded bucket, the
    // unit in Required — total never double-counts the dataset.
    $plan->refresh();
    expect($plan->required_size_bytes)->toBe(405_713_054_720)
        ->and($plan->excluded_size_bytes)->toBe(405_713_054_720)
        ->and($plan->total_size_bytes)->toBe(2 * 405_713_054_720);
});

test('named volume bound into two apps yields one included unit regardless of creation order', function (): void {
    $redis = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'redis',
        'name' => 'Redis',
    ]);

    $immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);

    // Same named volume, different du views (cache drift), different in-VM
    // mount paths — the volume name is the identity, the LARGER du view wins
    // the unit, and item creation order must not matter.
    $makeItems = function () use ($redis, $immich): array {
        $redisItem = StorageItem::factory()->forApplication($redis, 'photos_volume', '/data')
            ->asDockerVolume()
            ->create(['server_id' => $this->server->id, 'docker_volume_name' => 'photos', 'size_bytes' => 300_000_000_000]);

        $immichItem = StorageItem::factory()->forApplication($immich, 'photos_volume', '/photos')
            ->asDockerVolume()
            ->create(['server_id' => $this->server->id, 'docker_volume_name' => 'photos', 'size_bytes' => 378_000_000_000]);

        Classification::factory()->persistent()->create(['storage_item_id' => $redisItem->id]);
        Classification::factory()->persistent()->create(['storage_item_id' => $immichItem->id]);

        return [$redisItem, $immichItem];
    };

    $summarize = fn (BackupPlan $plan) => $plan->items->map(
        fn ($i) => [$i->storageItem->application->name, $i->included, $i->size_bytes,
            str_contains($i->reason, 'covered by parent') ? 'covered' : 'unit']
    )->sortBy(fn ($r) => $r[0])->values()->all();

    // Creation order A: Redis (smaller) first.
    [$redisItemA, $immichItemA] = $makeItems();
    $planA = app(BackupPlanBuilder::class)->build($this->server);
    $summaryA = $summarize($planA);
    $redisItemA->delete();
    $immichItemA->delete();

    // Creation order B: Immich (larger) first — ids swap, sizes do not.
    [$redisItemB, $immichItemB] = $makeItems();
    $planB = app(BackupPlanBuilder::class)->build($this->server);
    $summaryB = $summarize($planB);

    // Both orders: exactly one included unit — the LARGER du view (Immich,
    // 378GB) — the smaller bind annotates it. Outcome identical.
    $unitA = $planA->items->firstWhere('included', true);
    $unitB = $planB->items->firstWhere('included', true);

    expect($planA->items->where('included', true)->count())->toBe(1)
        ->and($unitA->size_bytes)->toBe(378_000_000_000)
        ->and($planB->items->where('included', true)->count())->toBe(1)
        ->and($unitB->size_bytes)->toBe(378_000_000_000)
        ->and($summaryA)->toBe($summaryB);
});

test('a REQUIRED item excluded without an included same-source ancestor blocks the plan instead of the Excluded bucket', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_photos', '/photos')
        ->create(['server_id' => $this->server->id, 'host_path' => '/mnt/tank/photos', 'size_bytes' => 405_713_054_720]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    // Force the orphan condition the same way the transactional test forces a
    // mid-build failure: a builder subclass whose REQUIRED items resolve
    // not-included. Structurally unreachable from the dedupe (it only
    // excludes with a real included same-source ancestor) — this pins the
    // contract: such an item must NEVER be silently bucketed as Excluded.
    $resolver = new BackupPolicyResolver;
    $builder = new class($resolver, new SharedMountPolicyResolver, new BackupExclusionResolver) extends BackupPlanBuilder
    {
        public function __construct(BackupPolicyResolver $resolver, SharedMountPolicyResolver $sharedMounts, BackupExclusionResolver $exclusionResolver)
        {
            parent::__construct($resolver, $sharedMounts, $exclusionResolver);
        }

        protected function includedFromPolicy(Policy $policy): bool
        {
            return $policy !== Policy::REQUIRED ? parent::includedFromPolicy($policy) : false;
        }
    };

    $plan = $builder->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)->firstOrFail();

    $plan->refresh();

    // Not Excluded: keeps the REQUIRED bucket AND blocks via blocked_reason.
    expect($planItem->included)->toBeFalse()
        ->and($planItem->reason)->not->toContain('covered by parent')
        ->and($plan->required_size_bytes)->toBe(405_713_054_720)
        ->and($plan->excluded_size_bytes)->toBe(0)
        ->and($plan->blocked_reason)->toBe(
            'Blocked by 1 REQUIRED path(s) excluded without an included same-source ancestor: /photos'
        );
});

test('resolves classification subpath excludes to host paths on an included plan item', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'photos-app',
        'name' => 'Photos App',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'photos_data', '/data')
        ->create([
            'server_id' => $this->server->id,
            'mount_path' => '/data',
            'host_path' => '/mnt/photos',
            'size_bytes' => 10737418240,
        ]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'excludes' => [['path' => 'thumbs', 'reason' => 'Generated thumbnails']],
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->excludes)->toBe([['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails']]);
});

test('classification excludes with a null host_path leave the plan item excludes empty', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'photos-app',
        'name' => 'Photos App',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'photos_data', '/data')
        ->create([
            'server_id' => $this->server->id,
            'mount_path' => '/data',
            'host_path' => null,
            'size_bytes' => 10737418240,
        ]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'excludes' => [['path' => 'thumbs', 'reason' => 'Generated thumbnails']],
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->excludes === null || $planItem->excludes === [])->toBeTrue();
});

test('a real Immich /data item classified via the shipped rules produces a plan item exclude resolved to the host path', function (): void {
    $immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
        'metadata' => ['labels' => []],
    ]);

    $item = StorageItem::factory()->forApplication($immich, 'immich_data', '/data')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/photos',
            'size_bytes' => 10737418240,
        ]);

    app(ClassificationRunner::class)->run($this->server);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->excludes)->toBe([['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);
});

test('a DERIVED + LIKELY cache classification becomes an ASK plan item, not EXCLUDE', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'generic',
        'name' => 'Generic',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'cache_volume', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    Classification::factory()->likely()->create([
        'storage_item_id' => $item->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::ASK)
        ->and($planItem->included)->toBeFalse();
});

test('manual plan_skip makes a REQUIRED item SKIP and not included with manual reason', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240, 'plan_skip' => true]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toContain('skipped by you')
        ->and($planItem->reason)->toContain('not backed up; unskip in the plan to restore');

    $plan->refresh();
    expect($plan->excluded_size_bytes)->toBe(10737418240)
        ->and($plan->required_size_bytes)->toBe(0);
});

test('manual plan_skip makes an ASK item SKIP with manual reason', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'generic',
        'name' => 'Generic',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824, 'plan_skip' => true]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $item->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toContain('skipped by you');
});

test('personal correction plus plan_skip is SKIP (manual wins)', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'jellyfin_data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5000000, 'plan_skip' => true]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via personal correction: persistent',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toContain('skipped by you')
        ->and($planItem->reason)->not->toContain('shared mount');
});

test('NOT_BACKABLE plus plan_skip stays EXCLUDE', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'generic',
        'name' => 'Generic',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'socket', '/run/docker.sock')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 0, 'plan_skip' => true]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::NOT_BACKABLE,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'NOT_BACKABLE: socket',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::EXCLUDE)
        ->and($planItem->included)->toBeFalse();
});

test('clearing plan_skip restores the matrix policy', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240, 'plan_skip' => true]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $planItem = BackupPlanItem::where('plan_id', $plan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($planItem->policy)->toBe(Policy::SKIP);

    $item->update(['plan_skip' => false]);
    $plan2 = app(BackupPlanBuilder::class)->build($this->server);
    $planItem2 = BackupPlanItem::where('plan_id', $plan2->id)->where('storage_item_id', $item->id)->firstOrFail();

    expect($planItem2->policy)->toBe(Policy::REQUIRED)
        ->and($planItem2->included)->toBeTrue()
        ->and($planItem2->reason)->not->toContain('skipped by you');
});

test('names new backup plans in the account timezone', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', 'UTC'));

    $this->user->update(['timezone' => 'Asia/Jerusalem']);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    expect($plan->name)->toEndWith('2026-01-15 12:00');

    Carbon::setTestNow();
});

test('stack exclusion turns every item of every service in that project into SKIP including PERSISTENT items', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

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

    // Create the stack exclusion
    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    // All items should be SKIP
    $configPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $configItem->id)
        ->firstOrFail();
    $cachePlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $cacheItem->id)
        ->firstOrFail();
    $mediaPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $mediaItem->id)
        ->firstOrFail();

    expect($configPlanItem->policy)->toBe(Policy::SKIP)
        ->and($configPlanItem->included)->toBeFalse()
        ->and($configPlanItem->reason)->toContain('excluded from backups (stack jellyfin)')
        ->and($configPlanItem->reason)->toContain('not backed up; re-enable backups to restore');

    expect($cachePlanItem->policy)->toBe(Policy::SKIP)
        ->and($cachePlanItem->included)->toBeFalse()
        ->and($cachePlanItem->reason)->toContain('excluded from backups (stack jellyfin)');

    expect($mediaPlanItem->policy)->toBe(Policy::SKIP)
        ->and($mediaPlanItem->included)->toBeFalse()
        ->and($mediaPlanItem->reason)->toContain('excluded from backups (stack jellyfin)');

    // All buckets should be 0 except excluded
    expect($plan->required_size_bytes)->toBe(0)
        ->and($plan->review_size_bytes)->toBe(0)
        ->and($plan->unknown_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(37580963840); // 10 + 5 + 20 GB
});

test('service created later in the same excluded project is skipped with no new exclusion row', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    // Create the stack exclusion
    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    $plan1 = app(BackupPlanBuilder::class)->build($this->server);

    $plan1->refresh();
    expect($plan1->excluded_size_bytes)->toBe(10737418240);

    // Add a new service to the same project
    $newServiceItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_logs', '/logs')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 2147483648]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $newServiceItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/logs',
    ]);

    $plan2 = app(BackupPlanBuilder::class)->build($this->server);

    $plan2->refresh();

    $newPlanItem = BackupPlanItem::where('plan_id', $plan2->id)
        ->where('storage_item_id', $newServiceItem->id)
        ->firstOrFail();

    expect($newPlanItem->policy)->toBe(Policy::SKIP)
        ->and($newPlanItem->included)->toBeFalse()
        ->and($newPlanItem->reason)->toContain('excluded from backups (stack jellyfin)');

    // Total excluded should include the new item
    expect($plan2->excluded_size_bytes)->toBe(12884901888); // 10 GB + 2 GB
});

test('standalone application exclusion turns its items into SKIP', function (): void {
    $genericApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'generic',
        'name' => 'Generic App',
        'compose_project' => null,
        'compose_working_dir' => null,
        'backup_excluded_at' => Carbon::now(),
    ]);

    $configItem = StorageItem::factory()->forApplication($genericApp, 'generic_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $dataItem = StorageItem::factory()->forApplication($genericApp, 'generic_data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: generic:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: generic:/data',
    ])->create(['storage_item_id' => $dataItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    $configPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $configItem->id)
        ->firstOrFail();
    $dataPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $dataItem->id)
        ->firstOrFail();

    expect($configPlanItem->policy)->toBe(Policy::SKIP)
        ->and($configPlanItem->included)->toBeFalse()
        ->and($configPlanItem->reason)->toContain('excluded from backups (application Generic App)')
        ->and($configPlanItem->reason)->toContain('not backed up; re-enable backups to restore');

    expect($dataPlanItem->policy)->toBe(Policy::SKIP)
        ->and($dataPlanItem->included)->toBeFalse()
        ->and($dataPlanItem->reason)->toContain('excluded from backups (application Generic App)');

    expect($plan->required_size_bytes)->toBe(0)
        ->and($plan->review_size_bytes)->toBe(0)
        ->and($plan->unknown_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(32212254720); // 10 + 20 GB
});

test('NOT_BACKABLE item remains EXCLUDE even when application is excluded', function (): void {
    $genericApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'generic',
        'name' => 'Generic App',
        'compose_project' => null,
        'compose_working_dir' => null,
        'backup_excluded_at' => Carbon::now(),
    ]);

    $socketItem = StorageItem::factory()->forApplication($genericApp, 'socket', '/run/docker.sock')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 0]);

    Classification::factory()->create([
        'storage_item_id' => $socketItem->id,
        'data_nature' => DataNature::NOT_BACKABLE,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'NOT_BACKABLE: socket',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    $socketPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $socketItem->id)
        ->firstOrFail();

    expect($socketPlanItem->policy)->toBe(Policy::EXCLUDE)
        ->and($socketPlanItem->included)->toBeFalse()
        ->and($socketPlanItem->reason)->not->toContain('excluded from backups (application');
});

test('excluded UNKNOWN item does not block plan finalization', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    // Create the stack exclusion
    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $plan->refresh();

    $unknownPlanItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $unknownItem->id)
        ->firstOrFail();

    expect($unknownPlanItem->policy)->toBe(Policy::SKIP)
        ->and($unknownPlanItem->included)->toBeFalse()
        ->and($unknownPlanItem->reason)->toContain('excluded from backups (stack jellyfin)');

    // Plan should NOT be blocked - excluded UNKNOWN item does not block
    expect($plan->blocked_reason)->toBeNull();
    expect($plan->unknown_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(1073741824);

    // Verify the plan can be finalized
    $finalization = app(PlanFinalization::class);
    expect($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();
});

test('manual plan_skip plus stack exclusion persists full reason without truncation', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin Media Server',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'jellyfin_data', '/var/lib/jellyfin/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5000000, 'plan_skip' => true]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via personal correction: persistent',
    ]);

    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->reason)->toContain('skipped by you')
        ->and($planItem->reason)->toContain('excluded from backups (stack ')
        ->and(strlen($planItem->reason))->toBeGreaterThan(255);
});
