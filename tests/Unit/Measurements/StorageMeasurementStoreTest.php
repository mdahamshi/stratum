<?php

use App\Models\Application;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\StorageItemSizeSnapshot;
use App\Services\Measurements\StorageMeasurementStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

$store = new StorageMeasurementStore;

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->application = Application::factory()->create(['server_id' => $this->server->id]);
    $this->item = StorageItem::factory()->forApplication($this->application, 'test-data', '/data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data',
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('records item size and retrieves growth over a window', function () use ($store): void {
    $base = Carbon::now();

    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($this->item, 1_000_000_000);

    Carbon::setTestNow($base->copy()->subHours(12));
    $store->recordItemSize($this->item, 1_500_000_000);

    Carbon::setTestNow($base);
    $store->recordItemSize($this->item, 2_000_000_000);

    Carbon::setTestNow();

    $growth = $store->itemGrowthOver($this->item, 24);
    expect($growth)->toBe(1_000_000_000);
});

it('returns null before a full window of history exists', function () use ($store): void {
    Carbon::setTestNow(now());
    $store->recordItemSize($this->item, 1_000_000_000);

    $growth = $store->itemGrowthOver($this->item, 24);
    expect($growth)->toBeNull();
});

it('returns null when snapshots exist but not enough span the window', function () use ($store): void {
    $base = Carbon::now();

    // Two snapshots both inside the 24h window — no anchor at-or-before window start
    Carbon::setTestNow($base->copy()->subHour());
    $store->recordItemSize($this->item, 1_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($this->item, 1_500_000_000);

    $growth = $store->itemGrowthOver($this->item, 24);
    expect($growth)->toBeNull();
});

it('prunes item snapshots older than 30 days', function () use ($store): void {
    // Record snapshot at time T
    Carbon::setTestNow(now());
    $store->recordItemSize($this->item, 500_000_000);

    expect(StorageItemSizeSnapshot::where('storage_item_id', $this->item->id)->count())->toBe(1);

    // Advance 31 days, record another snapshot (triggers pruning)
    Carbon::setTestNow(now()->addDays(31));
    $store->recordItemSize($this->item, 1_000_000_000);

    // Old snapshot should be pruned (older than 30 days from "now")
    $count = StorageItemSizeSnapshot::where('storage_item_id', $this->item->id)->count();
    expect($count)->toBe(1);

    $remaining = StorageItemSizeSnapshot::where('storage_item_id', $this->item->id)
        ->first();
    expect($remaining->size_bytes)->toBe(1_000_000_000);
});

it('records disk usage and retrieves latest with percentage', function () use ($store): void {
    Carbon::setTestNow(now()->subHours(2));
    $store->recordDiskUsage($this->server, '/mnt/data', 500_000_000_000, 1_000_000_000_000, '/dev/sda1');

    Carbon::setTestNow(now());
    $store->recordDiskUsage($this->server, '/mnt/data', 600_000_000_000, 1_000_000_000_000, '/dev/sda1');

    $latest = $store->latestDiskUsage($this->server, '/mnt/data');

    expect($latest)->not->toBeNull()
        ->and($latest['used_bytes'])->toBe(600_000_000_000)
        ->and($latest['total_bytes'])->toBe(1_000_000_000_000)
        ->and($latest['used_pct'])->toBe(60.0);

    $snapshot = DiskUsageSnapshot::where('server_id', $this->server->id)
        ->where('mount_target', '/mnt/data')
        ->latest('recorded_at')
        ->first();
    expect($snapshot->filesystem)->toBe('/dev/sda1');
});

it('returns null for latestDiskUsage when never measured', function () use ($store): void {
    $latest = $store->latestDiskUsage($this->server, '/mnt/never-measured');
    expect($latest)->toBeNull();
});

it('prunes disk snapshots older than 30 days per mount target', function () use ($store): void {
    // Record mount A snapshot at time T
    Carbon::setTestNow(now());
    $store->recordDiskUsage($this->server, '/mnt/a', 100_000_000_000, 200_000_000_000);

    // Record mount B snapshot at time T
    $store->recordDiskUsage($this->server, '/mnt/b', 50_000_000_000, 100_000_000_000);

    // Advance 31 days, record new snapshots (triggers pruning)
    Carbon::setTestNow(now()->addDays(31));
    $store->recordDiskUsage($this->server, '/mnt/a', 150_000_000_000, 200_000_000_000);
    $store->recordDiskUsage($this->server, '/mnt/b', 60_000_000_000, 100_000_000_000);

    // Old snapshots should be pruned, only new ones remain
    $countA = DiskUsageSnapshot::where('server_id', $this->server->id)
        ->where('mount_target', '/mnt/a')
        ->count();
    $countB = DiskUsageSnapshot::where('server_id', $this->server->id)
        ->where('mount_target', '/mnt/b')
        ->count();

    expect($countA)->toBe(1)
        ->and($countB)->toBe(1);
});

it('itemGrowthByMount returns per-item growth largest first scoped to mount', function () use ($store): void {
    $item2 = StorageItem::factory()->forApplication($this->application, 'test-other', '/other')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data/other',
    ]);

    $base = Carbon::now();

    // Item 1: grew 500MB over 24h
    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($this->item, 1_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($this->item, 1_500_000_000);

    // Item 2: grew 200MB over 24h
    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($item2, 2_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($item2, 2_200_000_000);

    // Item on different mount — should NOT appear
    $otherMountItem = StorageItem::factory()->forApplication($this->application, 'test-other-mount', '/data2')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/other/data2',
    ]);
    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($otherMountItem, 1_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($otherMountItem, 3_000_000_000);

    Carbon::setTestNow();

    $growth = $store->itemGrowthByMount($this->server, '/mnt/data', 24);

    expect($growth)->toHaveCount(2)
        ->and($growth[0]['growth_bytes'])->toBe(500_000_000)
        ->and($growth[1]['growth_bytes'])->toBe(200_000_000);
});

it('itemGrowthByMount excludes items with null or zero/negative growth', function () use ($store): void {
    Carbon::setTestNow(now()->subHours(24));
    $store->recordItemSize($this->item, 1_000_000_000);
    Carbon::setTestNow(now());
    $store->recordItemSize($this->item, 1_000_000_000);

    $growth = $store->itemGrowthByMount($this->server, '/mnt/data', 24);
    expect($growth)->toHaveCount(0);
});

it('itemGrowthByMount excludes items without a full window of history', function () use ($store): void {
    Carbon::setTestNow(now());
    $store->recordItemSize($this->item, 1_000_000_000);

    $growth = $store->itemGrowthByMount($this->server, '/mnt/data', 24);
    expect($growth)->toHaveCount(0);
});

it('itemGrowthByMount excludes items on sibling mounts with prefix overlap', function () use ($store): void {
    // A sibling mount like /mnt/data2 should NOT be matched by /mnt/data
    $siblingItem = StorageItem::factory()->forApplication($this->application, 'sibling-data', '/sibling')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data2/media',
    ]);

    $base = Carbon::now();

    // Item on /mnt/data — has growth
    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($this->item, 1_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($this->item, 2_000_000_000);

    // Item on /mnt/data2 — also has growth but is a sibling, NOT a child
    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($siblingItem, 500_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($siblingItem, 1_000_000_000);

    Carbon::setTestNow();

    $growth = $store->itemGrowthByMount($this->server, '/mnt/data', 24);

    expect($growth)->toHaveCount(1)
        ->and($growth[0]['growth_bytes'])->toBe(1_000_000_000);
});

it('itemGrowthByMount does not match a differently-cased mount prefix', function () use ($store): void {
    // Linux paths are case-sensitive, so /mnt/DATA is a different directory from
    // /mnt/data. Postgres LIKE is case-sensitive and honours that; SQLite's LIKE
    // is case-insensitive and would wrongly over-match. The query deliberately
    // uses `like`, not `ilike`, so the moved suite pins the Postgres semantics.
    $upperItem = StorageItem::factory()->forApplication($this->application, 'upper-data', '/upper')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/DATA/media',
    ]);

    $base = Carbon::now();

    Carbon::setTestNow($base->copy()->subHours(24));
    $store->recordItemSize($upperItem, 1_000_000_000);
    Carbon::setTestNow($base);
    $store->recordItemSize($upperItem, 2_000_000_000);
    Carbon::setTestNow();

    $growth = $store->itemGrowthByMount($this->server, '/mnt/data', 24);

    expect($growth)->toHaveCount(0);
});

it('pruning happens on record, keeping at most 30 days per subject', function () use ($store): void {
    // Record a snapshot at time T
    Carbon::setTestNow(now());
    $store->recordItemSize($this->item, 1_000_000_000);

    // Advance 31 days, record a new snapshot — old one should be pruned
    Carbon::setTestNow(now()->addDays(31));
    $store->recordItemSize($this->item, 2_000_000_000);

    $count = StorageItemSizeSnapshot::where('storage_item_id', $this->item->id)->count();
    expect($count)->toBe(1);
});

it('treats a zero-size window anchor as cannot-know and returns null', function () use ($store): void {
    $base = Carbon::now();

    Carbon::setTestNow($base->copy()->subHours(26));
    $store->recordItemSize($this->item, 148_695_916_098);

    Carbon::setTestNow($base->copy()->subHours(24)->subMinute());
    $store->recordItemSize($this->item, 0);

    Carbon::setTestNow($base);
    $store->recordItemSize($this->item, 148_944_785_550);

    Carbon::setTestNow();

    $growth = $store->itemGrowthOver($this->item, 24);

    expect($growth)->toBeNull();
});
