<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('dashboard renders server count for user\'s servers', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Server::factory()->count(3)->create(['user_id' => $user->id]);

    $response = $this->get(route('dashboard'));

    $response->assertSeeInOrder(['Servers', '3']);
});

test('dashboard renders UNKNOWN-tier storage item count', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $storageItem = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $storageItem->id,
        'tier' => Tier::UNKNOWN->value,
        'data_nature' => DataNature::UNRESOLVED->value,
        'confidence' => 0,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSeeInOrder(['UNKNOWN-tier storage items', '1']);
});

test('dashboard renders blocked plan count', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backupPlan = BackupPlan::factory()->create(['server_id' => $server->id, 'blocked_reason' => 'Unclassified items require review']);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSeeInOrder(['Blocked plans', '1']);
});

test('dashboard renders classification health with tier and data_nature counts', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Create storage items with different tier classifications
    $item1 = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'tier' => Tier::EXPLICIT->value,
        'data_nature' => DataNature::PERSISTENT->value,
        'confidence' => 95,
    ]);

    $item2 = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'tier' => Tier::CONFIDENT->value,
        'data_nature' => DataNature::REGENERATABLE->value,
        'confidence' => 80,
    ]);

    $item3 = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item3->id,
        'tier' => Tier::LIKELY->value,
        'data_nature' => DataNature::DERIVED->value,
        'confidence' => 65,
    ]);

    $item4 = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item4->id,
        'tier' => Tier::UNKNOWN->value,
        'data_nature' => DataNature::UNRESOLVED->value,
        'confidence' => 0,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    // Tier counts
    $response->assertSee('Classification health');
    $response->assertSee('Explicit');
    $response->assertSee('1');
    $response->assertSee('Confident');
    $response->assertSee('1');
    $response->assertSee('Likely');
    $response->assertSee('1');
    $response->assertSee('Unknown');
    $response->assertSee('1');

    // Token class for EXPLICIT tier chip (teal -> text-recovery-teal)
    $response->assertSee('text-recovery-teal');

    // DataNature counts
    $response->assertSee('Persistent');
    $response->assertSee('Regeneratable');
    $response->assertSee('Derived');
    $response->assertSee('Unresolved');
});

test('dashboard shows zero-state when no classifications exist', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create(['server_id' => $server->id]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('No classifications yet');
    $response->assertSee(route('classifications.index'));
});

test('dashboard classification health links to classifications page', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT->value,
        'data_nature' => DataNature::PERSISTENT->value,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee(route('classifications.index'));
});

test('dashboard classification health is scoped to authenticated user', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    $server1 = Server::factory()->create(['user_id' => $user1->id]);
    $item1 = StorageItem::factory()->create(['server_id' => $server1->id]);
    Classification::factory()->create([
        'storage_item_id' => $item1->id,
        'tier' => Tier::EXPLICIT->value,
        'data_nature' => DataNature::PERSISTENT->value,
    ]);

    $server2 = Server::factory()->create(['user_id' => $user2->id]);
    $item2 = StorageItem::factory()->create(['server_id' => $server2->id]);
    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'tier' => Tier::CONFIDENT->value,
        'data_nature' => DataNature::REGENERATABLE->value,
    ]);

    $this->actingAs($user1);

    $response = $this->get(route('dashboard'));

    // User1 should only see their own classification (EXPLICIT: 1)
    $response->assertSee('Explicit: 1');
    // User2's classification should not appear (CONFIDENT should be 0)
    $response->assertSee('Confident: 0');
});

test('dashboard renders last restore verification card with PASSED run', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 185, // 3m05s
        'started_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('Last restore verification');
    $response->assertSee('Passed');
    $response->assertSee('3m05s');
    $response->assertSee($run->started_at->diffForHumans());
    $response->assertSee(route('servers.verification', $server));
});

test('dashboard renders zero-state when no verification runs exist', function () {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('No restore verification yet');
    $response->assertSee(route('servers.index'));
});

test('dashboard last restore verification is scoped to authenticated user', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    $server1 = Server::factory()->create(['user_id' => $user1->id]);
    VerificationRun::factory()->create([
        'server_id' => $server1->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 185,
        'started_at' => now()->subMinutes(10),
    ]);

    $server2 = Server::factory()->create(['user_id' => $user2->id]);
    VerificationRun::factory()->create([
        'server_id' => $server2->id,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($user1);

    $response = $this->get(route('dashboard'));

    // User1 should see their run
    $response->assertSee('Last restore verification');
    $response->assertSee('Passed');
    $response->assertSee('3m05s');
    // User2's run should not appear
    $response->assertDontSee('5m00s');
});

test('dashboard renders QUEUED run with queued status string', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'status' => VerificationRunStatus::QUEUED,
        'rto_seconds' => null,
        'started_at' => now()->subMinutes(2),
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('Last restore verification');
    $response->assertSee('Queued');
    $response->assertSee(route('servers.verification', $server));
});

test('dashboard renders estimated backup size saved card with fixture plans', function () {
    $user = User::factory()->create();

    // Server 1: has finalized plan with EXCLUDE and REQUIRED items
    $server1 = Server::factory()->create(['user_id' => $user->id]);
    $plan1 = BackupPlan::factory()->create([
        'server_id' => $server1->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);
    // EXCLUDE item (included=false) with size_bytes = 5 GiB (5 * 1024^3)
    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'included' => false,
        'size_bytes' => 5 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);
    // REQUIRED item (included=true) with size_bytes = 15 GiB
    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'included' => true,
        'size_bytes' => 15 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    // Server 2: has finalized plan with EXCLUDE and REQUIRED items
    $server2 = Server::factory()->create(['user_id' => $user->id]);
    $plan2 = BackupPlan::factory()->create([
        'server_id' => $server2->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);
    // EXCLUDE item with size_bytes = 3 GiB
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => false,
        'size_bytes' => 3 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);
    // REQUIRED item with size_bytes = 7 GiB
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => true,
        'size_bytes' => 7 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    // Total saved = 5 + 3 = 8 GiB, Total = 5 + 15 + 3 + 7 = 30 GiB
    // Percentage = round(8/30 * 100) = 27%
    $response->assertSee('Estimated backup size saved');
    $response->assertSee('8 GB'); // saved
    $response->assertSee('27%'); // percentage
    $response->assertSee('of plan bytes excluded');
});

test('dashboard shows zero-state when no finalized plan exists', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    // No backup plan at all

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('Estimated backup size saved');
    $response->assertSee('—');
    $response->assertSee('no sized plan yet');
    $response->assertSee(route('plans.index'));
});

test('dashboard excludes null size_bytes from both saved and total sums', function () {
    $user = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);
    // EXCLUDE item with null size_bytes (should NOT count)
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'included' => false,
        'size_bytes' => null,
        'policy' => Policy::EXCLUDE,
    ]);
    // REQUIRED item with size_bytes = 10 GiB
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'included' => true,
        'size_bytes' => 10 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    // Only the REQUIRED item counts: saved = 0, total = 10 GiB
    $response->assertSee('Estimated backup size saved');
    $response->assertSee('0 B'); // saved is 0
    $response->assertSee('0%'); // 0/10 = 0%
});

test('dashboard estimated backup size saved is scoped to authenticated user', function () {
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    // User1's server with finalized plan
    $server1 = Server::factory()->create(['user_id' => $user1->id]);
    $plan1 = BackupPlan::factory()->create([
        'server_id' => $server1->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'included' => false,
        'size_bytes' => 8 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'included' => true,
        'size_bytes' => 12 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    // User2's server with finalized plan (larger sizes)
    $server2 = Server::factory()->create(['user_id' => $user2->id]);
    $plan2 = BackupPlan::factory()->create([
        'server_id' => $server2->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => false,
        'size_bytes' => 100 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => true,
        'size_bytes' => 200 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    $this->actingAs($user1);

    $response = $this->get(route('dashboard'));

    // User1 should only see their data: saved = 8 GiB, total = 20 GiB
    $response->assertSee('Estimated backup size saved');
    $response->assertSee('8 GB'); // user1's saved
    $response->assertSee('40%'); // 8/20 = 40%
    // User2's data should not appear
    $response->assertDontSee('100 GB');
});

test('dashboard ignores non-finalized plans', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Non-finalized plan (generated_at but no finalized_at)
    $plan1 = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'generated_at' => now()->subDay(),
        'finalized_at' => null,
        'blocked_reason' => null,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'included' => false,
        'size_bytes' => 100 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);

    // Finalized plan
    $plan2 = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subHour(),
        'blocked_reason' => null,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => false,
        'size_bytes' => 2 * 1024 * 1024 * 1024,
        'policy' => Policy::EXCLUDE,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'included' => true,
        'size_bytes' => 8 * 1024 * 1024 * 1024,
        'policy' => Policy::REQUIRED,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    // Only the finalized plan counts: saved = 2 GiB, total = 10 GiB
    $response->assertSee('Estimated backup size saved');
    $response->assertSee('2 GB');
    $response->assertSee('20%'); // 2/10 = 20%
    $response->assertDontSee('100 GB');
});

test('dashboard shows observed saving vs full disk from disk usage and completed backup', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    DiskUsageSnapshot::factory()->create([
        'server_id' => $server->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 10_000_000,
        'total_bytes' => 50_000_000,
        'recorded_at' => now(),
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 4_000_000,
                'stored_bytes' => 2_000_000,
            ],
        ],
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('Observed saving vs full disk: 80% (1.91 MB of 9.54 MB)');
});

test('dashboard does not show observed saving when no disk usage snapshot and no backup', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertDontSee('Observed saving vs full disk');
});
