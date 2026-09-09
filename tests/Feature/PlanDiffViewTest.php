<?php

use App\Enums\Policy;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('guests are redirected to login when visiting backup plans', function (): void {
    $this->get(route('plans.index'))->assertRedirect(route('login'));
});

test('first plan (no previous) shows no diff block', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertDontSee('data-test="plan-diff-'.$this->server->id.'"', false);
});

test('plan with previous shows diff block with added/removed/changed rows', function (): void {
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
    $newItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_new', '/new/path')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    // Previous plan: config (REQUIRED), cache (EXCLUDE), media (REVIEW)
    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 38654705664,
        'required_size_bytes' => 10737418240,
        'excluded_size_bytes' => 5368709120,
        'review_size_bytes' => 21474836480,
        'unknown_size_bytes' => 0,
        'generated_at' => now()->subDay(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /config — PERSISTENT / CONFIDENT — old reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $cacheItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /cache — DERIVED / CONFIDENT — old reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $mediaItem->id,
        'policy' => Policy::REVIEW,
        'included' => true,
        'size_bytes' => 21474836480,
        'reason' => 'Jellyfin /media — REGENERATABLE / CONFIDENT — old reason',
    ]);

    // Current plan: config (REQUIRED, reason changed), cache (now REQUIRED), media (removed), newItem (added as ASK)
    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'total_size_bytes' => 38654705664,
        'required_size_bytes' => 11811160064,
        'excluded_size_bytes' => 0,
        'review_size_bytes' => 21474836480,
        'unknown_size_bytes' => 1073741824,
        'generated_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /config — PERSISTENT / CONFIDENT — new reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $cacheItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /cache — PERSISTENT / CONFIDENT — new reason',
    ]);
    // mediaItem removed (no item in current plan)
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $newItem->id,
        'policy' => Policy::ASK,
        'included' => false,
        'size_bytes' => 1073741824,
        'reason' => 'Jellyfin /new/path — UNRESOLVED / UNKNOWN — no rule matched',
    ]);

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertSee('What changed since the last run')
        // Added row
        ->assertSee('data-test="diff-change-'.$newItem->id.'"', false)
        ->assertSee('Added')
        ->assertSee('Ask')
        ->assertSee('/new/path')
        // Removed row
        ->assertSee('data-test="diff-change-'.$mediaItem->id.'"', false)
        ->assertSee('Removed')
        ->assertSee('Review')
        ->assertSee('/media')
        // Changed row (policy: EXCLUDE -> REQUIRED)
        ->assertSee('data-test="diff-change-'.$cacheItem->id.'"', false)
        ->assertSee('Changed')
        ->assertSee('Excluded')
        ->assertSee('Required')
        ->assertSee('/cache')
        // Changed row (reason only)
        ->assertSee('data-test="diff-change-'.$configItem->id.'"', false)
        ->assertSee('Changed')
        ->assertSee('Reason changed')
        ->assertSee('old reason')
        ->assertSee('new reason')
        ->assertSee('/config');
});

test('plan with previous but zero changes shows "No changes since the last run" notice', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'generated_at' => now()->subDay(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Same reason',
    ]);

    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'generated_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Same reason',
    ]);

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertSee('What changed since the last run')
        ->assertSee('data-test="plan-diff-no-changes"', false)
        ->assertSee('No changes since the last run');
});

test('unknown trend renders counts newest to oldest', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item1 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown1', '/unknown1')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);
    $item2 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown2', '/unknown2')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 2147483648]);
    $item3 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown3', '/unknown3')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 536870912]);

    // Plan 1 (oldest): 2 ASK items
    $plan1 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'generated_at' => now()->subDays(2),
        'unknown_size_bytes' => 3221225472,
    ]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item1, 'storageItem')->ask()->create(['size_bytes' => 1073741824]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item2, 'storageItem')->ask()->create(['size_bytes' => 2147483648]);

    // Plan 2: 1 ASK item
    $plan2 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $plan1->id,
        'generated_at' => now()->subDay(),
        'unknown_size_bytes' => 536870912,
    ]);
    BackupPlanItem::factory()->for($plan2, 'plan')->for($item3, 'storageItem')->ask()->create(['size_bytes' => 536870912]);

    // Plan 3 (newest): 0 ASK items
    $plan3 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $plan2->id,
        'generated_at' => now(),
        'unknown_size_bytes' => 0,
    ]);
    // No ASK items in plan3

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSee('data-test="unknown-trend"', false)
        ->assertSee('UNKNOWN paths over recent runs')
        // Newest first: plan3 (0), plan2 (1), plan1 (2)
        ->assertSee('0 paths · 0 B')
        ->assertSee('1 paths · 512 MB')
        ->assertSee('2 paths · 3 GB');
});

test('user cannot see another user\'s plan diff', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);
    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'generated_at' => now()->subDay(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Old reason',
    ]);

    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'generated_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'New reason',
    ]);

    // Other user's server with plans
    $otherApp = Application::factory()->create([
        'server_id' => $otherServer->id,
        'name' => 'Other App',
    ]);
    $otherItem = StorageItem::factory()->forApplication($otherApp, 'other_data', '/data')
        ->create(['server_id' => $otherServer->id, 'size_bytes' => 10737418240]);

    $otherPreviousPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'generated_at' => now()->subDay(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $otherPreviousPlan->id,
        'storage_item_id' => $otherItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Other old',
    ]);
    $otherCurrentPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'previous_plan_id' => $otherPreviousPlan->id,
        'generated_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $otherCurrentPlan->id,
        'storage_item_id' => $otherItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'Other new',
    ]);

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertDontSee('data-test="plan-diff-'.$otherServer->id.'"', false);
});
