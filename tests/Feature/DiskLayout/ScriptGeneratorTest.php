<?php

use App\Enums\DataNature;
use App\Enums\ProxmoxGuestType;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\DiskLayout\ScriptGenerator;

it('computes disk size with 1.4x headroom rounded up to nearest 1GB', function (): void {
    // 10 GB × 1.4 = 14 GB exactly (already an integer multiple of 1 GB)
    expect(ScriptGenerator::computeDiskSize(10 * 1024 ** 3))->toBe(14 * 1024 ** 3);

    // 1 GB × 1.4 = 1.4 GB → ceil to 2 GB
    expect(ScriptGenerator::computeDiskSize(1024 ** 3))->toBe(2 * 1024 ** 3);

    // 0 bytes → 0 × 1.4 = 0 → 0 GB
    expect(ScriptGenerator::computeDiskSize(0))->toBe(0);

    // 50 GB × 1.4 = 70 GB → already integer, stays at 70 GB
    expect(ScriptGenerator::computeDiskSize(50 * 1024 ** 3))->toBe(70 * 1024 ** 3);

    // 100 MB × 1.4 = 140 MB → ceil to 1 GB
    expect(ScriptGenerator::computeDiskSize(100 * 1024 ** 2))->toBe(1024 ** 3);
});

it('generates hypervisor script mentioning storage pool and disk size', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
    ]);

    $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, 'local-zfs');

    expect($scripts)->toHaveKeys(['hypervisor', 'guest'])
        ->and($scripts['hypervisor'])->toContain('local-zfs')
        ->and($scripts['hypervisor'])->toContain('backup=0')
        ->and($scripts['hypervisor'])->toContain('14 GB')
        ->and($scripts['hypervisor'])->toContain('#!/usr/bin/env bash');
});

it('generates guest script mentioning mount point and restore-safety', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
    ]);

    $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, 'local-zfs');

    expect($scripts['guest'])->toContain('/mnt/cache')
        ->and($scripts['guest'])->toContain('mkfs')
        ->and($scripts['guest'])->toContain('rsync')
        ->and($scripts['guest'])->toContain('Restore-safety reminder')
        ->and($scripts['guest'])->toContain('verification-model.md §3')
        ->and($scripts['guest'])->toContain('/var/lib/docker/cache');
});

it('both scripts end with restore-safety reminder', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'size_bytes' => 5 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
    ]);

    $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, 'local-zfs');

    expect($scripts['hypervisor'])->toContain('Restore-safety reminder')
        ->and($scripts['guest'])->toContain('Restore-safety reminder');
});

it('marks hypervisor script as LXC when guest type is LXC', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::LXC)->create([
        'server_id' => $server->id,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'size_bytes' => 2 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
    ]);

    $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, 'local-lvm');

    expect($scripts['hypervisor'])->toContain('LXC')
        ->and($scripts['guest'])->toContain('LXC');
});

it('documents input provenance in script comments', function (): void {
    $server = Server::factory()->create();
    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'jellyfin_cache',
        'mount_path' => '/cache',
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
    ]);

    $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, 'local-zfs');

    expect($scripts['hypervisor'])->toContain('Inputs used to generate this script')
        ->and($scripts['hypervisor'])->toContain('jellyfin_cache')
        ->and($scripts['hypervisor'])->toContain('/cache')
        ->and($scripts['hypervisor'])->toContain('storage_item.size_bytes');
});
