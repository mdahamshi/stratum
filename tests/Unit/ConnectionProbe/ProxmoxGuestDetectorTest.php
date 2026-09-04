<?php

use App\Enums\ProxmoxGuestType;
use App\Services\ConnectionProbe\ProxmoxGuestDetector;

it('detects a Proxmox VM from a QEMU DMI vendor and parses its LVM pools', function (): void {
    $containerSignal = '';
    $dmiVendor = "QEMU\n";
    $lsblk = '{"blockdevices":['.
        '{"name":"vda","maj:min":"252:0","rm":false,"size":"80G","ro":false,"type":"disk","mountpoints":[],"children":['.
        '{"name":"vda1","maj:min":"252:1","rm":false,"size":"79.9G","ro":false,"type":"part","mountpoints":[],"children":['.
        '{"name":"vg0-root","maj:min":"253:0","rm":false,"size":"40G","ro":false,"type":"lvm","mountpoints":["/"]},'.
        '{"name":"vg0-swap","maj:min":"253:1","rm":false,"size":"2G","ro":false,"type":"lvm","mountpoints":[]}'.
        ']}]}]}';

    expect(ProxmoxGuestDetector::detect($containerSignal, $dmiVendor, $lsblk))->toBe([
        'is_proxmox_guest' => true,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'proxmox_storage_pools' => ['vg0'],
    ]);
});

it('detects a Proxmox VM from a KVM DMI vendor', function (): void {
    expect(ProxmoxGuestDetector::detectGuestType('', "KVM\n"))->toBe(ProxmoxGuestType::VM);
});

it('detects an LXC container from the systemd container signal', function (): void {
    $containerSignal = "lxc\n";
    $dmiVendor = '';
    $zfs = '{"blockdevices":['.
        '{"name":"vda","maj:min":"252:0","rm":false,"size":"80G","ro":false,"type":"disk","mountpoints":[],"children":['.
        '{"name":"vda1","maj:min":"252:1","rm":false,"size":"79G","ro":false,"type":"part","mountpoints":[],"children":['.
        '{"name":"rpool","maj:min":"0:0","rm":false,"size":"76G","ro":false,"type":"zpool","mountpoints":["/"]}'.
        ']}]}]}';

    expect(ProxmoxGuestDetector::detect($containerSignal, $dmiVendor, $zfs))->toBe([
        'is_proxmox_guest' => true,
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
        'proxmox_storage_pools' => ['rpool'],
    ]);
});

it('detects LXC from the lxc-libvirt variant of the container signal', function (): void {
    expect(ProxmoxGuestDetector::detectGuestType("lxc-libvirt\n", ''))->toBe(ProxmoxGuestType::LXC);
});

it('treats a bare-metal vendor as not a Proxmox guest', function (): void {
    expect(ProxmoxGuestDetector::detect('', "Dell Inc.\n", ''))->toBe([
        'is_proxmox_guest' => false,
        'proxmox_guest_type' => null,
        'proxmox_storage_pools' => null,
    ]);
});

it('does not treat a docker container signal as LXC, falling through to DMI', function (): void {
    expect(ProxmoxGuestDetector::detectGuestType("docker\n", ''))->toBeNull()
        ->and(ProxmoxGuestDetector::detectGuestType("docker\n", "QEMU\n"))->toBe(ProxmoxGuestType::VM);
});

it('gathers, dedupes and sorts pools across LVM, zpool and zvol devices', function (): void {
    $lsblk = '{"blockdevices":['.
        '{"name":"sda","maj:min":"8:0","rm":false,"size":"512G","ro":false,"type":"disk","mountpoints":[],"children":['.
        '{"name":"vg0-root","maj:min":"253:0","rm":false,"size":"100G","ro":false,"type":"lvm","mountpoints":["/"],"children":['.
        '{"name":"vg0-swap","maj:min":"253:1","rm":false,"size":"4G","ro":false,"type":"lvm","mountpoints":[]}'.
        ']},'.
        '{"name":"rpool","maj:min":"0:0","rm":false,"size":"300G","ro":false,"type":"zpool","mountpoints":["/data"]},'.
        '{"name":"tank/data/vm-100-disk-0","maj:min":"0:1","rm":false,"size":"20G","ro":false,"type":"zvol","mountpoints":[]}'.
        ']}]}';

    expect(ProxmoxGuestDetector::storagePools($lsblk))->toBe(['rpool', 'tank', 'vg0']);
});

it('returns no pools for empty, malformed or pool-less lsblk output', function (string $raw): void {
    expect(ProxmoxGuestDetector::storagePools($raw))->toBe([]);
})->with([
    '',
    'not json',
    '{"blockdevices":[]}',
    '{"blockdevices":[{"name":"sda","maj:min":"8:0","rm":false,"size":"512G","ro":false,"type":"disk","mountpoints":[]}]}',
]);
