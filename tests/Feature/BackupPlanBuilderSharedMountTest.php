<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\PlanFinalization;

/**
 * The shared-mount early step end to end (backup-model.md §1).
 *
 * Every `shared_remote` mount is ASK by default (host-managed, review pending);
 * a personal `UserClassificationCorrection` on the path is the only opt-in that
 * stands the gate down.
 */
beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Home',
        'hostname' => 'home.lan',
    ]);
    $this->nas = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'NAS',
        'hostname' => 'home-nas',
    ]);
    $this->immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);
});

function givenFindmnt(Server $server, array $findmnt): void
{
    HostFact::factory()->create([
        'server_id' => $server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $findmnt, 'df' => []],
    ]);
}

it('stands the shared gate down for a PERSISTENT personal correction, making the item REQUIRED/included with the host-preference note', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
            ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
        ]],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
            'size_bytes' => 405_713_054_720,
        ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via personal correction: persistent, originally unknown',
    ])->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::REQUIRED)
        ->and($planItem->included)->toBeTrue()
        ->and($planItem->reason)->toBe(
            'Immich /photos — PERSISTENT / EXPLICIT — EXPLICIT via personal correction: persistent, originally unknown'
            .' — shared mount — personally classified; prefer backing up at the host'
        );
});

it('SKIPs an external shared mount, does not block finalization, and counts its size into excluded_size_bytes (not unknown)', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'nas.example.net:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
            'size_bytes' => 100,
        ]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toEndWith('shared mount from nas.example.net — host-managed; skipped from this consumer — back up at the host');

    expect(app(PlanFinalization::class)->blockingItems($plan))->toHaveCount(0);
    expect($plan->unknown_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(100);

    app(PlanFinalization::class)->finalize($plan);
    expect($plan->fresh()->finalized_at)->not->toBeNull();
});

it('SKIPs an unresolved (no findmnt) shared mount, does not block finalization, and counts its size into excluded_size_bytes (not unknown)', function (): void {
    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
            'size_bytes' => 100,
        ]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $item->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->reason)->toEndWith('shared mount — host-managed; skipped from this consumer — back up at the host');

    expect(app(PlanFinalization::class)->blockingItems($plan))->toHaveCount(0);
    expect($plan->unknown_size_bytes)->toBe(0)
        ->and($plan->excluded_size_bytes)->toBe(100);

    app(PlanFinalization::class)->finalize($plan);
    expect($plan->fresh()->finalized_at)->not->toBeNull();
});

it('SKIPs an app-declared EXPLICIT classification without the personal-correction prefix', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
            'size_bytes' => 100,
        ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'EXPLICIT via curated rule: immich:/photos',
    ])->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::SKIP)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toEndWith('shared mount from home-nas — host-managed; skipped from this consumer — back up at the host');
});

it('resolves a shared item whose classification is NOT_BACKABLE to EXCLUDE (not SKIP)', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
            'size_bytes' => 100,
        ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::NOT_BACKABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 100,
        'reason' => 'CONFIDENT via curated rule: not backable',
    ])->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::EXCLUDE)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->not->toContain('shared mount');
});

it('leaves a local mount on the normal matrix path with no shared reason', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
            ['target' => '/mnt/zfs', 'source' => 'zpool/tank', 'fstype' => 'zfs', 'options' => 'rw,xattr'],
        ]],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/zfs/photos',
            'mount_scope' => 'local',
        ]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'reason' => 'CONFIDENT via curated rule: immich:/photos',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::REQUIRED)
        ->and($planItem->included)->toBeTrue()
        ->and($planItem->reason)->toBe('Immich /photos — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: immich:/photos');
});
