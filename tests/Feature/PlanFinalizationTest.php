<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Exceptions\PlanBlockedException;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\PlanFinalization;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('finalize succeeds when the plan is REQUIRED-only', function (): void {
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

    $finalization = app(PlanFinalization::class);

    expect($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();

    $result = $finalization->finalize($plan);

    expect($result->finalized_at)->not->toBeNull()
        ->and($result->blocked_reason)->toBeNull();
});

test('finalize succeeds when REVIEW (REGENERATABLE) items exist — REGENERATABLE does not block', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    expect($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();

    $result = $finalization->finalize($plan);

    expect($result->finalized_at)->not->toBeNull()
        ->and($result->blocked_reason)->toBeNull();
});

test('finalize sets blocked_reason + throws PlanBlockedException when a single ASK item exists', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    expect($finalization->blockingItems($plan))->toHaveCount(1)
        ->and($plan->blocked_reason)->toBeNull();

    $blockingItems = $finalization->blockingItems($plan);
    expect($blockingItems->first()->mount_path)->toBe('/data/custom')
        ->and($blockingItems->first()->policy)->toBe(Policy::ASK);

    $exception = null;
    try {
        $finalization->finalize($plan);
    } catch (PlanBlockedException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->count())->toBe(1)
        ->and($exception->blockingItems()->count())->toBe(1)
        ->and($exception->blockingItems()->first()->mount_path)->toBe('/data/custom');

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull()
        ->and($plan->blocked_reason)->toBe('Blocked by 1 path(s): /data/custom');
});

test('finalize sets blocked_reason + throws PlanBlockedException when multiple ASK items exist', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem1 = StorageItem::factory()->forApplication($jellyfin, 'custom_data_1', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    $unknownItem2 = StorageItem::factory()->forApplication($jellyfin, 'custom_data_2', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 2147483648]);

    $unknownItem3 = StorageItem::factory()->forApplication($jellyfin, 'custom_data_3', '/tmp')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 536870912]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem1->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem2->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem3->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    expect($finalization->blockingItems($plan))->toHaveCount(3)
        ->and($plan->blocked_reason)->toBeNull();

    $blockingItems = $finalization->blockingItems($plan);
    $mountPaths = $blockingItems->pluck('mount_path')->all();
    expect($mountPaths)->toBe(['/data/custom', '/media', '/tmp']);

    $exception = null;
    try {
        $finalization->finalize($plan);
    } catch (PlanBlockedException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->count())->toBe(3)
        ->and($exception->blockingItems()->count())->toBe(3);

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull()
        ->and($plan->blocked_reason)->toBe('Blocked by 3 path(s): /data/custom, /media, /tmp');
});

test('blocked_reason caps at 5 mount paths with +N more suffix', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Create 7 ASK items
    for ($i = 1; $i <= 7; $i++) {
        $item = StorageItem::factory()->forApplication($jellyfin, "custom_data_{$i}", "/data/path{$i}")
            ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

        Classification::factory()->unresolved()->create([
            'storage_item_id' => $item->id,
            'reason' => 'UNKNOWN: no signal matched',
        ]);
    }

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    $exception = null;
    try {
        $finalization->finalize($plan);
    } catch (PlanBlockedException $e) {
        $exception = $e;
    }

    $plan->refresh();
    expect($plan->blocked_reason)->toBe('Blocked by 7 path(s): /data/path1, /data/path2, /data/path3, /data/path4, /data/path5 … +2 more');
});

test('blockingItems() false/true mirrors the finalization logic', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Plan with only REQUIRED items
    $requiredItem = StorageItem::factory()->forApplication($jellyfin, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $requiredItem->id,
    ]);

    $plan1 = app(BackupPlanBuilder::class)->build($this->server);

    expect(app(PlanFinalization::class)->blockingItems($plan1))->toHaveCount(0)
        ->and($plan1->blocked_reason)->toBeNull();

    // Plan with ASK items
    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'unknown', '/unknown')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
    ]);

    $plan2 = app(BackupPlanBuilder::class)->build($this->server);

    expect(app(PlanFinalization::class)->blockingItems($plan2))->toHaveCount(1)
        ->and($plan2->blocked_reason)->toBeNull();
});

test('exception carries the right blocking items and count', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item1 = StorageItem::factory()->forApplication($jellyfin, 'unknown1', '/path/a')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    $item2 = StorageItem::factory()->forApplication($jellyfin, 'unknown2', '/path/b')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create(['storage_item_id' => $item1->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $item2->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    $exception = null;
    try {
        $finalization->finalize($plan);
    } catch (PlanBlockedException $e) {
        $exception = $e;
    }

    expect($exception->count())->toBe(2)
        ->and($exception->blockingItems()->count())->toBe(2)
        ->and($exception->blockingItems()->pluck('mount_path')->all())->toBe(['/path/a', '/path/b']);
});

test('finalized_at stays null when blocked', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'unknown', '/unknown')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    try {
        $finalization->finalize($plan);
    } catch (PlanBlockedException) {
        // Expected
    }

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull();
});

test('double-finalize throws LogicException', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    // First finalize succeeds
    $finalization->finalize($plan);

    // Second finalize should throw LogicException
    $exception = null;
    try {
        $finalization->finalize($plan->fresh());
    } catch (LogicException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->getMessage())->toBe('plan already finalized');
});

test('blockingItems orders deterministically by storage_item_id asc', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Create items in specific order - storage_item_id will be assigned in this order
    $itemA = StorageItem::factory()->forApplication($jellyfin, 'unknownA', '/path/a')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    $itemB = StorageItem::factory()->forApplication($jellyfin, 'unknownB', '/path/b')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    $itemC = StorageItem::factory()->forApplication($jellyfin, 'unknownC', '/path/c')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $itemB->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $itemC->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    $blockingItems = $finalization->blockingItems($plan);
    $mountPaths = $blockingItems->pluck('mount_path')->all();

    // Should be ordered by storage_item_id asc (creation order)
    expect($mountPaths)->toBe(['/path/a', '/path/b', '/path/c']);
});

test('REVIEW and EXCLUDE items never block finalization', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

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

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    expect($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();

    $result = $finalization->finalize($plan);

    expect($result->finalized_at)->not->toBeNull()
        ->and($result->blocked_reason)->toBeNull();
});

test('plan with mixed REQUIRED + REVIEW + EXCLUDE (no ASK) finalizes successfully', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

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

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $finalization = app(PlanFinalization::class);

    expect($plan->items)->toHaveCount(3)
        ->and($plan->items->where('policy', Policy::ASK))->toHaveCount(0)
        ->and($finalization->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();

    $result = $finalization->finalize($plan);

    expect($result->finalized_at)->not->toBeNull()
        ->and($result->blocked_reason)->toBeNull();
});
