<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Exceptions\PlanBlockedException;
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
 * `Home` plans a plan for a container bound into an NFS export that `home-nas`
 * — the user's other Stratum server — actually owns. The classification is the
 * strongest one the matrix has (PERSISTENT×EXPLICIT, what a user's own
 * "keep this" correction produces, which alone means REQUIRED), so a passing
 * test proves the gate ran BEFORE the matrix lookup and overrode it.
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
    // NOT $this->app — that property is Laravel's test-case application container.
    $this->immich = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
    ]);
});

/**
 * Record a real `findmnt -J` table on the planned server's HostFact.
 */
function givenFindmnt(Server $server, array $findmnt): void
{
    HostFact::factory()->create([
        'server_id' => $server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $findmnt, 'df' => []],
    ]);
}

it('EXCLUDEs a shared mount whose source host is another of the user servers, overriding a REQUIRED classification', function (): void {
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

    expect($planItem->policy)->toBe(Policy::EXCLUDE)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toBe(
            'Immich /photos — PERSISTENT / EXPLICIT — EXPLICIT via personal correction: persistent, originally unknown'
            .' — shared from home-nas, backed up at owner'
        );

    // The bytes are counted once, as excluded — never as required on the consumer.
    $plan->refresh();
    expect($plan->excluded_size_bytes)->toBe(405_713_054_720)
        ->and($plan->required_size_bytes)->toBe(0)
        ->and($plan->total_size_bytes)->toBe(405_713_054_720);
});

it('does not block finalization when the shared mount is owned by a Stratum server', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
        ]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    expect(app(PlanFinalization::class)->blockingItems($plan))->toHaveCount(0)
        ->and($plan->blocked_reason)->toBeNull();
});

it('ASKs and blocks finalization for a shared mount exported by a host that is not a Stratum server', function (): void {
    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'nas.example.net:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
        ]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $item->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::ASK)
        ->and($planItem->included)->toBeFalse()
        ->and($planItem->reason)->toBe(
            'Immich /photos — UNRESOLVED / UNKNOWN — UNKNOWN: no signal matched'
            .' — shared from nas.example.net, source is not a Stratum server'
        );

    expect(app(PlanFinalization::class)->blockingItems($plan))->toHaveCount(1)
        ->and($plan->blocked_reason)->toBeNull();

    app(PlanFinalization::class)->finalize($plan);
})->throws(PlanBlockedException::class);

it('ASKs and blocks finalization when the shared mount source cannot be resolved at all', function (): void {
    // Server was never probed: no HostFact, so no findmnt table, so no source.
    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
        ]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $item->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::ASK)
        ->and($planItem->reason)->toBe(
            'Immich /photos — UNRESOLVED / UNKNOWN — UNKNOWN: no signal matched'
            .' — shared mount, source host unresolved — review pending'
        )
        ->and(app(PlanFinalization::class)->blockingItems($plan))->toHaveCount(1)
        ->and($plan->blocked_reason)->toBeNull();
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

it('does not treat another user\'s same-named server as the owner', function (): void {
    $otherUser = User::factory()->create();
    Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Someone Elses NAS',
        'hostname' => 'stranger-nas',
    ]);

    givenFindmnt($this->server, [
        ['target' => '/mnt/tank', 'source' => 'stranger-nas:/tank/photos', 'fstype' => 'nfs', 'options' => 'rw'],
    ]);

    $item = StorageItem::factory()->forApplication($this->immich, 'immich_photos', '/photos')
        ->create([
            'server_id' => $this->server->id,
            'host_path' => '/mnt/tank/photos',
            'mount_scope' => 'shared_remote',
        ]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->policy)->toBe(Policy::ASK)
        ->and($planItem->reason)->toEndWith('— shared from stranger-nas, source is not a Stratum server');
});
