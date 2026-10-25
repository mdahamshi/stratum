<?php

use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Measurements\DiskFootprintCalculator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2025-01-01 00:00:00'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('counts same-device bind alias once via MAX and sums by filesystem', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/data',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    // Same filesystem mounted at different mount points (bind aliases)
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/mnt/data',
        'used_bytes' => 1000,
        'total_bytes' => 2000,
        'recorded_at' => now(),
    ]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 1500,
        'total_bytes' => 2000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBe(1500);
});

it('excludes overlay/tmpfs rows', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')->create([
        'server_id' => $server->id,
        'host_path' => '/data',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => 'overlay',
        'mount_target' => '/',
        'used_bytes' => 5000,
        'total_bytes' => 10000,
        'recorded_at' => now(),
    ]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => 'tmpfs',
        'mount_target' => '/run',
        'used_bytes' => 100,
        'total_bytes' => 1000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBeNull();
});

it('excludes a real device hosting no included item', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/backup/data',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    // Real device but mounted elsewhere, not hosting included item
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sdb1',
        'mount_target' => '/var/log',
        'used_bytes' => 2000,
        'total_bytes' => 4000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBeNull();
});

it('counts mount where included-item host path is under it (ancestor prefix)', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/data/app',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sdc1',
        'mount_target' => '/mnt/data',
        'used_bytes' => 3000,
        'total_bytes' => 6000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBe(3000);
});

it('returns null when zero candidates', function (): void {
    $server = Server::factory()->create();

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBeNull();
});

it('counts root mount hosting included item under root', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->forApplication($app, 'data', '/srv')->create([
        'server_id' => $server->id,
        'host_path' => '/srv',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/vda1',
        'mount_target' => '/',
        'used_bytes' => 42000,
        'total_bytes' => 100000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBe(42000);
});

it('uses the newest row per mount and sums across mounts', function (): void {
    $server = Server::factory()->create();
    $app = Application::factory()->create(['server_id' => $server->id]);

    $itemA = StorageItem::factory()->forApplication($app, 'data1', '/data1')->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/a/app',
    ]);
    $itemB = StorageItem::factory()->forApplication($app, 'data2', '/data2')->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/b/app',
    ]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id, 'finalized_at' => now()]);
    $classification = Classification::factory()->create();
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $itemA->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $itemB->id,
        'classification_id' => $classification->id,
        'included' => true,
    ]);

    // Mount A: older row (should be ignored)
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/mnt/a',
        'used_bytes' => 500,
        'total_bytes' => 2000,
        'recorded_at' => now()->subMinutes(2),
    ]);
    // Mount A: newer row (should be used)
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/mnt/a',
        'used_bytes' => 1000,
        'total_bytes' => 2000,
        'recorded_at' => now()->subMinute(),
    ]);
    // Mount B: single row
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sdb1',
        'mount_target' => '/mnt/b',
        'used_bytes' => 2000,
        'total_bytes' => 4000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    // Should use newer row for mount A (1000) + mount B (2000) = 3000
    // If it incorrectly used older row for mount A: 500 + 2000 = 2500
    expect($calc->forServer($server))->toBe(3000);
});

it('counts mount hosting staging root with no included plan items', function (): void {
    $server = Server::factory()->create();

    // No backup plan with included items - staging root should still be counted

    // Mount /var/tmp hosts the default staging_dir /var/tmp/stratum
    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sdd1',
        'mount_target' => '/var/tmp',
        'used_bytes' => 4000,
        'total_bytes' => 8000,
        'recorded_at' => now(),
    ]);

    $calc = app(DiskFootprintCalculator::class);
    expect($calc->forServer($server))->toBe(4000);
});
