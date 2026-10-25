<?php

namespace Tests\Unit\Backup;

use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Backup\BackupSavings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('latest-run stored_bytes wins', function (): void {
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

    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 1000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now()->subMinutes(10),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 800,
                'stored_bytes' => 200,
            ],
        ],
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 900,
                'stored_bytes' => 300,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['stored_bytes'])->toBe(300)
        ->and($result['stored_source'])->toBe('latest')
        ->and($result['scanned_bytes'])->toBe(900)
        ->and($result['baseline_bytes'])->toBe(1000);
});

it('fallback to first-run bytes_added when latest lacks stored_bytes', function (): void {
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

    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 2000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now()->subHours(2),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 1500,
                'bytes_added' => 500,
            ],
        ],
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now()->subHour(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 1600,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['stored_bytes'])->toBe(500)
        ->and($result['stored_source'])->toBe('first_run')
        ->and($result['scanned_bytes'])->toBe(1600);
});

it('missing baseline -> nulls', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 800,
                'stored_bytes' => 200,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['baseline_bytes'])->toBeNull()
        ->and($result['reduction_pct'])->toBeNull()
        ->and($result['coverage_pct'])->toBeNull();
});

it('exact rounding math on a chosen pair', function (): void {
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

    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 1000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 333,
                'stored_bytes' => 333,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['reduction_pct'])->toBe(67)
        ->and($result['coverage_pct'])->toBe(33);
});

it('excluded_bytes flows from a finalized plan', function (): void {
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

    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 1000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 500,
                'stored_bytes' => 100,
            ],
        ],
    ]);

    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
        'excluded_size_bytes' => 777,
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['excluded_bytes'])->toBe(777);
});

it('no completed backup and no finalized plan -> all metrics null', function (): void {
    $server = Server::factory()->create();

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['scanned_bytes'])->toBeNull()
        ->and($result['stored_bytes'])->toBeNull()
        ->and($result['stored_source'])->toBeNull()
        ->and($result['reduction_pct'])->toBeNull()
        ->and($result['coverage_pct'])->toBeNull()
        ->and($result['excluded_bytes'])->toBeNull();
});

it('completed backup with total_bytes but no stored_bytes and no bytes_added -> stored_bytes and stored_source null', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 800,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['stored_bytes'])->toBeNull()
        ->and($result['stored_source'])->toBeNull()
        ->and($result['scanned_bytes'])->toBe(800);
});

it('finalized plan with blocked_reason set and excluded_size_bytes = 777 -> excluded_bytes null', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    // Create a completed backup so scanned_bytes is not null
    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 500,
                'stored_bytes' => 100,
            ],
        ],
    ]);

    // A blocked plan is NOT the latest unblocked plan - so excluded_bytes should be null
    BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => 'unknown_volume_detected',
        'excluded_size_bytes' => 777,
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    expect($result['excluded_bytes'])->toBeNull();
});

it('first-run fallback selects earliest qualifying row when multiple have bytes_added', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 2000,
        'recorded_at' => now(),
    ]);

    // Earlier backup (should win) - has bytes_added
    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now()->subHours(3),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 1500,
                'bytes_added' => 300,
            ],
        ],
    ]);

    // Later backup - also has bytes_added (should NOT win because earlier one qualifies)
    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now()->subHour(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 1600,
                'bytes_added' => 800,
            ],
        ],
    ]);

    // Another even later backup - no bytes_added (no stored_bytes either)
    Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 1700,
            ],
        ],
    ]);

    $result = app(BackupSavings::class)->forServer($server);

    // The earliest qualifying row (300) should win, not the later one (800)
    expect($result['stored_bytes'])->toBe(300)
        ->and($result['stored_source'])->toBe('first_run')
        ->and($result['scanned_bytes'])->toBe(1700);
});

it('first-run fallback does not hydrate all completed backups (model-hydration assertion)', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => '/dev/sda1',
        'mount_target' => '/data',
        'used_bytes' => 2000,
        'recorded_at' => now(),
    ]);

    // Create 10 completed backups with various manifest states
    for ($i = 1; $i <= 10; $i++) {
        Backup::factory()->create([
            'server_id' => $server->id,
            'destination_id' => $destination->id,
            'completed_at' => now()->subHours(11 - $i),
            'manifest' => [
                'snapshot' => [
                    'total_bytes' => 1000 + $i * 100,
                    'bytes_added' => $i <= 5 ? $i * 50 : null, // Only first 5 have bytes_added
                ],
            ],
        ]);
    }

    // Count the number of Backup models hydrated during the fallback
    // Using a static property on the test class to avoid closure scope issues
    static $hydratedCount = 0;
    $hydratedCount = 0;

    Backup::observe(new class
    {
        public function retrieved($model): void
        {
            global $hydratedCount;
            $hydratedCount++;
        }
    });

    $result = app(BackupSavings::class)->forServer($server);

    // The earliest qualifying row has bytes_added=50 (i=1), so only 1 row should be hydrated for the fallback
    // (not all 10 completed backups). Plus 1 for latestCompletedBackup = 2 total.
    // Use $GLOBALS to access the global variable
    expect($GLOBALS['hydratedCount'] ?? 0)->toBe(2)
        ->and($result['stored_bytes'])->toBe(50)
        ->and($result['stored_source'])->toBe('first_run');
});
