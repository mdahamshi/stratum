<?php

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\PlanDiffService;
use App\Services\PlanItemSnapshot;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->service = new PlanDiffService;
});

test('first plan (previous = null) -> every item is added with current snapshot populated', function (): void {
    $plan = BackupPlan::factory()->for($this->server)->create();

    $item1 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    $item2 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 2000]);

    BackupPlanItem::factory()->for($plan, 'plan')->for($item1, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — persistent app data',
        'size_bytes' => 1000,
    ]);
    BackupPlanItem::factory()->for($plan, 'plan')->for($item2, 'storageItem')->create([
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'DERIVED / CONFIDENT — cache path',
        'size_bytes' => 2000,
    ]);

    $diff = $this->service->diff($plan);

    expect($diff)->toHaveCount(2);

    // Verify both are 'added' with correct order (storage_item_id asc)
    $change1 = $diff->firstWhere('storageItemId', $item1->id);
    $change2 = $diff->firstWhere('storageItemId', $item2->id);

    expect($change1->change)->toBe('added')
        ->and($change1->previous)->toBeNull()
        ->and($change1->current)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change1->current->policy)->toBe(Policy::REQUIRED)
        ->and($change1->current->included)->toBeTrue()
        ->and($change1->current->reason)->toBe('PERSISTENT / CONFIDENT — persistent app data');

    expect($change2->change)->toBe('added')
        ->and($change2->previous)->toBeNull()
        ->and($change2->current)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change2->current->policy)->toBe(Policy::EXCLUDE)
        ->and($change2->current->included)->toBeFalse()
        ->and($change2->current->reason)->toBe('DERIVED / CONFIDENT — cache path');
});

test('identical plans (same storage items, same policy/included/reason) -> empty diff', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 5000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — persistent app data',
        'size_bytes' => 5000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — persistent app data',
        'size_bytes' => 5000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toBeEmpty();
});

test('policy changed (REQUIRED -> EXCLUDE) -> one changed entry with both snapshots exact', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 3000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — persistent app data',
        'size_bytes' => 3000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'DERIVED / CONFIDENT — cache path',
        'size_bytes' => 3000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->storageItemId)->toBe($item->id)
        ->and($change->previous)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change->previous->policy)->toBe(Policy::REQUIRED)
        ->and($change->previous->included)->toBeTrue()
        ->and($change->previous->reason)->toBe('PERSISTENT / CONFIDENT — persistent app data')
        ->and($change->current)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change->current->policy)->toBe(Policy::EXCLUDE)
        ->and($change->current->included)->toBeFalse()
        ->and($change->current->reason)->toBe('DERIVED / CONFIDENT — cache path');
});

test('reason changed only -> changed entry', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 4000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — old reason',
        'size_bytes' => 4000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — new reason',
        'size_bytes' => 4000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->previous->reason)->toBe('PERSISTENT / CONFIDENT — old reason')
        ->and($change->current->reason)->toBe('PERSISTENT / CONFIDENT — new reason')
        ->and($change->previous->policy)->toBe($change->current->policy)
        ->and($change->previous->included)->toBe($change->current->included);
});

test('included flipped only -> changed entry', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 6000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REVIEW,
        'included' => true,
        'reason' => 'REGENERATABLE / CONFIDENT — review needed',
        'size_bytes' => 6000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REVIEW,
        'included' => false,
        'reason' => 'REGENERATABLE / CONFIDENT — review needed',
        'size_bytes' => 6000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->previous->included)->toBeTrue()
        ->and($change->current->included)->toBeFalse()
        ->and($change->previous->policy)->toBe($change->current->policy)
        ->and($change->previous->reason)->toBe($change->current->reason);
});

test('item present in previous only -> removed (current null)', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 7000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'PERSISTENT / CONFIDENT — persistent app data',
        'size_bytes' => 7000,
    ]);
    // No corresponding item in current plan

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('removed')
        ->and($change->storageItemId)->toBe($item->id)
        ->and($change->previous)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change->previous->policy)->toBe(Policy::REQUIRED)
        ->and($change->previous->included)->toBeTrue()
        ->and($change->current)->toBeNull();
});

test('item present in current only -> added (previous null)', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 8000]);

    // No item in previous plan
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::ASK,
        'included' => false,
        'reason' => 'UNRESOLVED / UNKNOWN — no rule matched',
        'size_bytes' => 8000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('added')
        ->and($change->storageItemId)->toBe($item->id)
        ->and($change->previous)->toBeNull()
        ->and($change->current)->toBeInstanceOf(PlanItemSnapshot::class)
        ->and($change->current->policy)->toBe(Policy::ASK)
        ->and($change->current->included)->toBeFalse();
});

test('mixed diff (1 added + 1 removed + 1 changed + 1 unchanged) -> exact 3 entries, deterministic storage_item_id order', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item1 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]); // will be added
    $item2 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 2000]); // will be removed
    $item3 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 3000]); // will be changed
    $item4 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 4000]); // unchanged

    // Previous plan has item2, item3, item4
    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item2, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'old',
        'size_bytes' => 2000,
    ]);
    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item3, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'old reason',
        'size_bytes' => 3000,
    ]);
    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item4, 'storageItem')->create([
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'same reason',
        'size_bytes' => 4000,
    ]);

    // Current plan has item1, item3 (changed), item4 (unchanged)
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item1, 'storageItem')->create([
        'policy' => Policy::ASK,
        'included' => false,
        'reason' => 'new item',
        'size_bytes' => 1000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item3, 'storageItem')->create([
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'new reason',
        'size_bytes' => 3000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item4, 'storageItem')->create([
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'same reason',
        'size_bytes' => 4000,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(3);

    // Verify order is by storage_item_id asc
    $ids = $diff->pluck('storageItemId')->all();
    expect($ids)->toBe([$item1->id, $item2->id, $item3->id]);

    // Verify change types
    $change1 = $diff->firstWhere('storageItemId', $item1->id);
    $change2 = $diff->firstWhere('storageItemId', $item2->id);
    $change3 = $diff->firstWhere('storageItemId', $item3->id);

    expect($change1->change)->toBe('added')
        ->and($change2->change)->toBe('removed')
        ->and($change3->change)->toBe('changed');
});

test('unknownPileOverTime over 3-plan chain -> counts + summed bytes, ASK-only, newest -> oldest order', function (): void {
    $plan1 = BackupPlan::factory()->for($this->server)->create(['generated_at' => now()->subDays(2)]);
    $plan2 = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $plan1->id, 'generated_at' => now()->subDay()]);
    $plan3 = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $plan2->id, 'generated_at' => now()]);

    $item1 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    $item2 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 2000]);
    $item3 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 3000]);
    $item4 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 4000]);
    $item5 = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 5000]);

    // Plan 1: 2 ASK items (1000 + 2000), 1 REQUIRED (ignored)
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item1, 'storageItem')->ask()->create(['size_bytes' => 1000]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item2, 'storageItem')->ask()->create(['size_bytes' => 2000]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item3, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'persistent',
        'size_bytes' => 3000,
    ]);

    // Plan 2: 1 ASK item (4000), 1 REVIEW (ignored)
    BackupPlanItem::factory()->for($plan2, 'plan')->for($item4, 'storageItem')->ask()->create(['size_bytes' => 4000]);
    BackupPlanItem::factory()->for($plan2, 'plan')->for($item5, 'storageItem')->create([
        'policy' => Policy::REVIEW,
        'included' => true,
        'reason' => 'regeneratable',
        'size_bytes' => 5000,
    ]);

    // Plan 3: 0 ASK items
    BackupPlanItem::factory()->for($plan3, 'plan')->for($item1, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'now persistent',
        'size_bytes' => 1000,
    ]);

    $result = $this->service->unknownPileOverTime($plan3);

    expect($result)->toHaveCount(3);

    // Newest first (plan3, plan2, plan1)
    expect($result[0]['plan_id'])->toBe($plan3->id)
        ->and($result[0]['unknown_item_count'])->toBe(0)
        ->and($result[0]['unknown_size_bytes'])->toBe(0)
        ->and($result[0]['generated_at'])->toEqual($plan3->generated_at);

    expect($result[1]['plan_id'])->toBe($plan2->id)
        ->and($result[1]['unknown_item_count'])->toBe(1)
        ->and($result[1]['unknown_size_bytes'])->toBe(4000)
        ->and($result[1]['generated_at'])->toEqual($plan2->generated_at);

    expect($result[2]['plan_id'])->toBe($plan1->id)
        ->and($result[2]['unknown_item_count'])->toBe(2)
        ->and($result[2]['unknown_size_bytes'])->toBe(3000)
        ->and($result[2]['generated_at'])->toEqual($plan1->generated_at);
});

test('chain plan with zero ASK items -> unknown_item_count 0, unknown_size_bytes 0', function (): void {
    $plan = BackupPlan::factory()->for($this->server)->create();

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 10000]);
    BackupPlanItem::factory()->for($plan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'persistent',
        'size_bytes' => 10000,
    ]);

    $result = $this->service->unknownPileOverTime($plan);

    expect($result)->toHaveCount(1)
        ->and($result[0]['unknown_item_count'])->toBe(0)
        ->and($result[0]['unknown_size_bytes'])->toBe(0);
});

test('cycle guard: self-referencing previous_plan_id terminates and returns <= 100 entries', function (): void {
    $plan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => null]);

    // Create self-reference
    $plan->previous_plan_id = $plan->id;
    $plan->save();

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    BackupPlanItem::factory()->for($plan, 'plan')->for($item, 'storageItem')->ask()->create(['size_bytes' => 1000]);

    $result = $this->service->unknownPileOverTime($plan);

    // Should terminate and return exactly 1 entry (the plan itself)
    expect($result)->toHaveCount(1)
        ->and($result[0]['plan_id'])->toBe($plan->id)
        ->and($result[0]['unknown_item_count'])->toBe(1)
        ->and($result[0]['unknown_size_bytes'])->toBe(1000);
});

test('unknownPileOverTime on single no-previous plan -> exactly 1 entry (itself)', function (): void {
    $plan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => null]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 5000]);
    BackupPlanItem::factory()->for($plan, 'plan')->for($item, 'storageItem')->ask()->create(['size_bytes' => 5000]);

    $result = $this->service->unknownPileOverTime($plan);

    expect($result)->toHaveCount(1)
        ->and($result[0]['plan_id'])->toBe($plan->id)
        ->and($result[0]['unknown_item_count'])->toBe(1)
        ->and($result[0]['unknown_size_bytes'])->toBe(5000)
        ->and($result[0]['generated_at'])->toEqual($plan->generated_at);
});

test('unknownPileOverTime respects 100 plan cap', function (): void {
    // Build a chain of 101 plans
    $plans = [];
    $previous = null;
    for ($i = 0; $i < 101; $i++) {
        $plan = BackupPlan::factory()->for($this->server)->create([
            'previous_plan_id' => $previous?->id,
            'generated_at' => now()->subDays(100 - $i),
        ]);
        $plans[] = $plan;
        $previous = $plan;
    }

    // Add one ASK item to each plan - create items directly to avoid unique name constraint
    foreach ($plans as $index => $plan) {
        $item = StorageItem::create([
            'server_id' => $this->server->id,
            'name' => 'item_'.$index,
            'mount_path' => '/data',
            'size_bytes' => 1000,
            'mount_type' => 'bind',
        ]);
        BackupPlanItem::factory()->for($plan, 'plan')->for($item, 'storageItem')->ask()->create(['size_bytes' => 1000]);
    }

    $result = $this->service->unknownPileOverTime($plans[100]);

    // Should cap at 100 entries
    expect($result)->toHaveCount(100);

    // Should be newest first
    expect($result[0]['plan_id'])->toBe($plans[100]->id);
    expect($result[99]['plan_id'])->toBe($plans[1]->id); // plan[0] is the 101st, should be dropped
});

test('unknownPileOverTime treats null size_bytes as 0', function (): void {
    $plan = BackupPlan::factory()->for($this->server)->create();

    $itemWithSize = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 5000]);
    $itemNullSize = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => null]);

    BackupPlanItem::factory()->for($plan, 'plan')->for($itemWithSize, 'storageItem')->ask()->create(['size_bytes' => 5000]);
    BackupPlanItem::factory()->for($plan, 'plan')->for($itemNullSize, 'storageItem')->ask()->create(['size_bytes' => null]);

    $result = $this->service->unknownPileOverTime($plan);

    expect($result)->toHaveCount(1)
        ->and($result[0]['unknown_item_count'])->toBe(2)
        ->and($result[0]['unknown_size_bytes'])->toBe(5000); // null treated as 0
});

test('exclude added only -> one changed entry carrying the new excludes', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);

    $previousExcludes = [];
    $currentExcludes = [
        ['path' => '/srv/app/cache', 'reason' => 'disposable cache'],
    ];

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $previousExcludes,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $currentExcludes,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->storageItemId)->toBe($item->id)
        ->and($change->previous->excludes)->toBe($previousExcludes)
        ->and($change->current->excludes)->toBe($currentExcludes);
});

test('exclude removed only -> one changed entry carrying the previous excludes', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);

    $previousExcludes = [
        ['path' => '/srv/app/cache', 'reason' => 'disposable cache'],
    ];
    $currentExcludes = [];

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $previousExcludes,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $currentExcludes,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->previous->excludes)->toBe($previousExcludes)
        ->and($change->current->excludes)->toBe($currentExcludes);
});

test('exclude reason changed only -> one changed entry', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => [['path' => '/srv/app/cache', 'reason' => 'old exclude reason']],
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => [['path' => '/srv/app/cache', 'reason' => 'new exclude reason']],
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toHaveCount(1);

    $change = $diff->first();

    expect($change->change)->toBe('changed')
        ->and($change->previous->excludes)->toBe([['path' => '/srv/app/cache', 'reason' => 'old exclude reason']])
        ->and($change->current->excludes)->toBe([['path' => '/srv/app/cache', 'reason' => 'new exclude reason']]);
});

test('identical excludes -> no change', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);

    $excludes = [
        ['path' => '/srv/app/cache', 'reason' => 'disposable cache'],
        ['path' => '/srv/app/tmp', 'reason' => null],
    ];

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $excludes,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
        'excludes' => $excludes,
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    expect($diff)->toBeEmpty();
});

test('diff only counts policy/included/reason/excludes changes, not size_bytes', function (): void {
    $previousPlan = BackupPlan::factory()->for($this->server)->create();
    $currentPlan = BackupPlan::factory()->for($this->server)->create(['previous_plan_id' => $previousPlan->id]);

    $item = StorageItem::factory()->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);

    BackupPlanItem::factory()->for($previousPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 1000,
    ]);
    BackupPlanItem::factory()->for($currentPlan, 'plan')->for($item, 'storageItem')->create([
        'policy' => Policy::REQUIRED,
        'included' => true,
        'reason' => 'same reason',
        'size_bytes' => 2000, // size changed but policy/included/reason same
    ]);

    $diff = $this->service->diff($currentPlan, $previousPlan);

    // No change should be reported since only size_bytes differs
    expect($diff)->toBeEmpty();
});
