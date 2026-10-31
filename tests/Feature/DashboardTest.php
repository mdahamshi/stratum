<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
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

test('dashboard renders aggregate backup savings hero card from disk usage and completed backup', function () {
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

    $response->assertSee('backup-savings-card');
    $response->assertSee('80%');
    $response->assertSee('Less data backed up');
    $response->assertSee('1.91 MB');
    $response->assertSee('9.54 MB');
    $response->assertSee('3.81 MB');
    $response->assertSee('Actual backup is 1.91 MB of a 9.54 MB full-disk baseline');
});

test('dashboard renders not measured savings card when no disk usage snapshot and no backup', function () {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('backup-savings-card');
    $response->assertSee('Not measured yet');
});

test('dashboard aggregates backup savings across the authenticated user\'s servers', function () {
    $user = User::factory()->create();

    $serverA = Server::factory()->create(['user_id' => $user->id]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $serverA->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 10_000_000,
        'total_bytes' => 50_000_000,
        'recorded_at' => now(),
    ]);
    Backup::factory()->create([
        'server_id' => $serverA->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 4_000_000,
                'stored_bytes' => 2_000_000,
            ],
        ],
    ]);

    $serverB = Server::factory()->create(['user_id' => $user->id]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $serverB->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 30_000_000,
        'total_bytes' => 60_000_000,
        'recorded_at' => now(),
    ]);
    Backup::factory()->create([
        'server_id' => $serverB->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 12_000_000,
                'stored_bytes' => 3_000_000,
            ],
        ],
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('88%');
    $response->assertSee('4.77 MB');
    $response->assertSee('38.15 MB');
});

test('dashboard backup savings is scoped to the authenticated user', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $serverA = Server::factory()->create(['user_id' => $userA->id]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $serverA->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 10_000_000,
        'total_bytes' => 50_000_000,
        'recorded_at' => now(),
    ]);
    Backup::factory()->create([
        'server_id' => $serverA->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 4_000_000,
                'stored_bytes' => 2_000_000,
            ],
        ],
    ]);

    $serverB = Server::factory()->create(['user_id' => $userB->id]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $serverB->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 30_000_000,
        'total_bytes' => 60_000_000,
        'recorded_at' => now(),
    ]);
    Backup::factory()->create([
        'server_id' => $serverB->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'total_bytes' => 12_000_000,
                'stored_bytes' => 3_000_000,
            ],
        ],
    ]);

    $this->actingAs($userA);

    $response = $this->get(route('dashboard'));

    $response->assertSee('80%');
    $response->assertSee('1.91 MB');
    $response->assertSee('9.54 MB');
    $response->assertDontSee('88%');
});

test('dashboard ignores a server with a baseline but no completed backup', function () {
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

    $baselineOnly = Server::factory()->create(['user_id' => $user->id]);
    DiskUsageSnapshot::factory()->create([
        'server_id' => $baselineOnly->id,
        'filesystem' => 'ext4',
        'mount_target' => '/',
        'used_bytes' => 30_000_000,
        'total_bytes' => 60_000_000,
        'recorded_at' => now(),
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee('80%');
    $response->assertSee('1.91 MB');
    $response->assertSee('9.54 MB');
    $response->assertDontSee('100%');
    $response->assertDontSee('38.15 MB');
});

test('sidebar shows the configured app version', function () {
    config(['app.version' => 'stratum-test-version-42']);

    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertSee('data-test="app-version"', false);
    $response->assertSee('stratum-test-version-42');
});
