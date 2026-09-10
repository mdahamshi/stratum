<?php

use App\Enums\DataNature;
use App\Enums\ProxmoxGuestType;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\DiskLayout\EscalationResolver;
use App\Services\PathSignatureBuilder;

/**
 * Host fixture: a Proxmox guest with an sda system disk (512G) and
 * sda1 mounted at /. The cache volume lives at /var/lib/docker/cache on sda.
 */
function makeProxmoxHostFixture(): array
{
    return [
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
                    ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ]],
                ['name' => 'sdb', 'size' => '100G', 'type' => 'disk', 'children' => []],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
                ]],
                ['target' => '/mnt/data', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'children' => []],
            ],
            'df' => [
                ['filesystem' => '/dev/sda1', 'size' => '488G', 'used' => '120G', 'avail' => '348G', 'use_percent' => '26%', 'mounted_on' => '/'],
            ],
        ],
    ];
}

it('returns empty when host is not a Proxmox guest', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
        'disk_layout' => makeProxmoxHostFixture()['disk_layout'],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $corrections = collect();
    $storageItems = $server->storageItems()->with('classifications')->get();

    $result = EscalationResolver::evaluate($hostFact, $storageItems, $corrections);

    expect($result)->toBeEmpty();
});

it('flags DERIVED path on same physical disk as system disk', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    // Cache on sda1 (same as root / on sda)
    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $corrections = collect();

    $result = EscalationResolver::evaluate($hostFact, $storageItems, $corrections);

    expect($result)->toHaveCount(1)
        ->and($result[0]->id)->toBe($item->id);
});

it('flags REGENERATABLE path on same physical disk as system disk', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/media',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toHaveCount(1)
        ->and($result[0]->id)->toBe($item->id);
});

it('does not flag PERSISTENT path even on same physical disk', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/config',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toBeEmpty();
});

it('does not flag DERIVED path on a different physical disk', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    // Cache on /mnt/data (sdb — separate disk from sda system disk)
    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/mnt/data/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toBeEmpty();
});

it('respects user correction overriding DERIVED to PERSISTENT', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $signature = PathSignatureBuilder::forItem($item);
    $corrections = collect([$signature => DataNature::PERSISTENT]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, $corrections);

    expect($result)->toBeEmpty();
});

it('respects user correction overriding PERSISTENT to DERIVED (flags after override)', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    $signature = PathSignatureBuilder::forItem($item);
    $corrections = collect([$signature => DataNature::DERIVED]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, $corrections);

    expect($result)->toHaveCount(1)
        ->and($result[0]->id)->toBe($item->id);
});

it('skips items with no host_path', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => null,
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toBeEmpty();
});

it('returns empty when host has no disk_layout', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        'disk_layout' => null,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toBeEmpty();
});

it('returns empty when lsblk contains no disk-type entry (all partitions)', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ['name' => 'sdb1', 'size' => '100G', 'type' => 'part'],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => []],
            ],
            'df' => [],
        ],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toBeEmpty();
});

it('handles LXC guest type the same as VM for escalation', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::LXC)->create([
        'server_id' => $server->id,
        ...makeProxmoxHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'application_id' => null,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::UNKNOWN,
    ]);

    $storageItems = $server->storageItems()->with('classifications')->get();
    $result = EscalationResolver::evaluate($hostFact, $storageItems, collect());

    expect($result)->toHaveCount(1)
        ->and($result[0]->id)->toBe($item->id);
});
