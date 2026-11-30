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
