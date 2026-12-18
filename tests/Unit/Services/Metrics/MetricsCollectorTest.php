<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Metrics\MetricsCollector;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
    ]);
    $this->application = Application::factory()->create(['server_id' => $this->server->id]);
    $this->collector = new MetricsCollector;
});

it('returns all metrics with null/zero defaults for a fresh server', function (): void {
    $metrics = $this->collector->collect($this->server);

    expect($metrics['classified_items'])->toBe(0)
        ->and($metrics['unknown_items'])->toBe(0)
        ->and($metrics['unknown_bytes'])->toBe(0)
        ->and($metrics['included_bytes'])->toBeNull()
        ->and($metrics['excluded_bytes'])->toBeNull()
        ->and($metrics['restores_total'])->toBe(0)
        ->and($metrics['restores_failed'])->toBe(0)
        ->and($metrics['verification_runs_total'])->toBe(0)
        ->and($metrics['verification_runs_failed'])->toBe(0)
        ->and($metrics['avg_rto_seconds'])->toBeNull()
        ->and($metrics['first_backup_seconds'])->toBeNull();
});

it('counts classified_items and unknown_items from classifications', function (): void {
    $item1 = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
    ]);
    $item2 = StorageItem::factory()->forApplication($this->application, 'item2', '/data2')->create([
        'server_id' => $this->server->id,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'tier' => Tier::EXPLICIT,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'tier' => Tier::CONFIDENT,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'tier' => Tier::UNKNOWN,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['classified_items'])->toBe(2)
        ->and($metrics['unknown_items'])->toBe(1);
});

it('sums unknown_bytes from storage items with UNKNOWN tier', function (): void {
    $item1 = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
        'size_bytes' => 1000000000,
    ]);
    $item2 = StorageItem::factory()->forApplication($this->application, 'item2', '/data2')->create([
        'server_id' => $this->server->id,
        'size_bytes' => 2000000000,
    ]);
    $item3 = StorageItem::factory()->forApplication($this->application, 'item3', '/data3')->create([
        'server_id' => $this->server->id,
        'size_bytes' => 500000000,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'tier' => Tier::UNKNOWN,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'tier' => Tier::UNKNOWN,
    ]);
    // item3 has CONFIDENT tier, should not count
    Classification::factory()->create([
        'storage_item_id' => $item3->id,
        'tier' => Tier::CONFIDENT,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['unknown_bytes'])->toBe(3000000000);
});

it('treats null size_bytes as 0 in unknown_bytes sum', function (): void {
    $itemWithSize = StorageItem::factory()->forApplication($this->application, 'sized', '/data1')->create([
        'server_id' => $this->server->id,
        'size_bytes' => 1000000000,
    ]);
    $itemWithoutSize = StorageItem::factory()->forApplication($this->application, 'unsized', '/data2')->create([
        'server_id' => $this->server->id,
        'size_bytes' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $itemWithSize->id,
        'tier' => Tier::UNKNOWN,
    ]);
    Classification::factory()->create([
        'storage_item_id' => $itemWithoutSize->id,
        'tier' => Tier::UNKNOWN,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['unknown_bytes'])->toBe(1000000000);
});

it('returns null for included_bytes and excluded_bytes when no backup plan exists', function (): void {
    $metrics = $this->collector->collect($this->server);

    expect($metrics['included_bytes'])->toBeNull()
        ->and($metrics['excluded_bytes'])->toBeNull();
});

it('sums included_bytes and excluded_bytes from latest backup plan', function (): void {
    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $item1 = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
    ]);
    $item2 = StorageItem::factory()->forApplication($this->application, 'item2', '/data2')->create([
        'server_id' => $this->server->id,
    ]);
    $item3 = StorageItem::factory()->forApplication($this->application, 'item3', '/data3')->create([
        'server_id' => $this->server->id,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item1->id,
        'included' => true,
        'size_bytes' => 1000000000,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item2->id,
        'included' => true,
        'size_bytes' => 2000000000,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item3->id,
        'included' => false,
        'size_bytes' => 500000000,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['included_bytes'])->toBe(3000000000)
        ->and($metrics['excluded_bytes'])->toBe(500000000);
});

it('uses the most recently created backup plan when multiple exist', function (): void {
    $oldPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'created_at' => now()->subDays(2),
    ]);
    $newPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'created_at' => now()->subDay(),
    ]);

    $item1 = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
    ]);
    $item2 = StorageItem::factory()->forApplication($this->application, 'item2', '/data2')->create([
        'server_id' => $this->server->id,
    ]);

    // Old plan has different values
    BackupPlanItem::factory()->create([
        'plan_id' => $oldPlan->id,
        'storage_item_id' => $item1->id,
        'included' => true,
        'size_bytes' => 999999999,
    ]);

    // New plan should be used
    BackupPlanItem::factory()->create([
        'plan_id' => $newPlan->id,
        'storage_item_id' => $item1->id,
        'included' => true,
        'size_bytes' => 1000000000,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $newPlan->id,
        'storage_item_id' => $item2->id,
        'included' => false,
        'size_bytes' => 2000000000,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['included_bytes'])->toBe(1000000000)
        ->and($metrics['excluded_bytes'])->toBe(2000000000);
});

it('treats null size_bytes as 0 in included/excluded bytes sum', function (): void {
    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $item1 = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
    ]);
    $item2 = StorageItem::factory()->forApplication($this->application, 'item2', '/data2')->create([
        'server_id' => $this->server->id,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item1->id,
        'included' => true,
        'size_bytes' => 1000000000,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item2->id,
        'included' => true,
        'size_bytes' => null,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['included_bytes'])->toBe(1000000000);
});

it('counts restores_total and restores_failed', function (): void {
    Restore::factory()->count(3)->create([
        'server_id' => $this->server->id,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Restore::factory()->count(2)->create([
        'server_id' => $this->server->id,
        'status' => RestoreStatus::FAILED,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['restores_total'])->toBe(5)
        ->and($metrics['restores_failed'])->toBe(2);
});

it('counts verification_runs_total and verification_runs_failed', function (): void {
    VerificationRun::factory()->count(4)->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
    ]);
    VerificationRun::factory()->count(1)->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::FAILED,
    ]);
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['verification_runs_total'])->toBe(6)
        ->and($metrics['verification_runs_failed'])->toBe(1);
});

it('calculates avg_rto_seconds as integer mean of PASSED runs', function (): void {
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 100,
    ]);
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 200,
    ]);
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
    ]);
    // FAILED run should not count
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::FAILED,
        'rto_seconds' => 500,
    ]);
    // Null rto_seconds should not count
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => null,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['avg_rto_seconds'])->toBe(200); // (100+200+300)/3 = 200
});

it('returns null avg_rto_seconds when no PASSED runs with rto_seconds', function (): void {
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::FAILED,
        'rto_seconds' => 100,
    ]);
    VerificationRun::factory()->create([
        'server_id' => $this->server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => null,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['avg_rto_seconds'])->toBeNull();
});

it('calculates first_backup_seconds from server creation to first completed backup', function (): void {
    $base = Carbon::parse('2026-01-15 12:00:00');

    Carbon::setTestNow($base);
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => 'connected',
        'created_at' => now()->subHours(2),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subMinutes(30),
    ]);

    $collector = new MetricsCollector;
    $metrics = $collector->collect($server);

    // 2 hours = 7200 seconds, first backup at 1 hour ago = 3600 seconds after creation
    // So 7200 - 3600 = 3600 seconds
    expect($metrics['first_backup_seconds'])->toBe(3600);

    Carbon::setTestNow();
});

it('returns null first_backup_seconds when no completed backup exists', function (): void {
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'status' => BackupStatus::RUNNING,
        'completed_at' => null,
    ]);
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'status' => BackupStatus::FAILED,
        'completed_at' => now(),
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['first_backup_seconds'])->toBeNull();
});

it('returns null first_backup_seconds when completed_at is null', function (): void {
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => null,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['first_backup_seconds'])->toBeNull();
});

it('returns 0 for unknown_bytes when no UNKNOWN classifications exist', function (): void {
    $item = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
        'size_bytes' => 1000000000,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['unknown_items'])->toBe(0)
        ->and($metrics['unknown_bytes'])->toBe(0);
});

it('returns 0 for included_bytes/excluded_bytes when plan has no items with size_bytes', function (): void {
    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
    ]);

    $item = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'included' => true,
        'size_bytes' => null,
    ]);

    $metrics = $this->collector->collect($this->server);

    expect($metrics['included_bytes'])->toBe(0)
        ->and($metrics['excluded_bytes'])->toBe(0);
});

it('unknown rate drops when UNKNOWN classification is resolved', function (): void {
    // Create a non-stale storage item
    $item = StorageItem::factory()->forApplication($this->application, 'item1', '/data1')->create([
        'server_id' => $this->server->id,
        'is_stale' => false,
    ]);

    // Create an initial UNKNOWN classification
    $initialClassification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::UNKNOWN,
    ]);

    // Run collector - should have 1 classified item, 1 unknown item = 100% unknown rate
    $initialMetrics = $this->collector->collect($this->server);
    expect($initialMetrics['classified_items'])->toBe(1);
    expect($initialMetrics['unknown_items'])->toBe(1);
    $initialUnknownRate = ($initialMetrics['unknown_items'] / $initialMetrics['classified_items']) * 100;
    expect($initialUnknownRate)->toBe(100);

    // Resolve the UNKNOWN classification by creating a newer classification with known tier
    $resolvedClassification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT,
    ]);

    // Run collector again - should still have 1 classified item, but now 0 unknown items = 0% unknown rate
    $resolvedMetrics = $this->collector->collect($this->server);
    expect($resolvedMetrics['classified_items'])->toBe(1);
    expect($resolvedMetrics['unknown_items'])->toBe(0);
    $resolvedUnknownRate = ($resolvedMetrics['unknown_items'] / $resolvedMetrics['classified_items']) * 100;
    expect($resolvedUnknownRate)->toBe(0);

    // Verify that the unknown rate dropped
    expect($resolvedUnknownRate)->toBeLessThan($initialUnknownRate);
});
