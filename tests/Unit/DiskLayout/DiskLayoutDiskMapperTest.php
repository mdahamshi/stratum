<?php

use App\Support\DiskLayoutDiskMapper;

$lsblkFixture = [
    'lsblk' => [
        ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
            ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
        ]],
        ['name' => 'sdb', 'size' => '100G', 'type' => 'disk', 'children' => [
            ['name' => 'sdb1', 'size' => '100G', 'type' => 'part'],
        ]],
        ['name' => 'dm-0', 'size' => '50G', 'type' => 'lvm', 'children' => []],
    ],
    'findmnt' => [
        ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
            ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
        ]],
        ['target' => '/mnt/data', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'children' => []],
    ],
    'df' => [],
];

it('maps host path to backing device via findmnt', function () use ($lsblkFixture): void {
    expect(DiskLayoutDiskMapper::backingDevice($lsblkFixture, '/var/lib/docker/cache'))
        ->toBe('/dev/sda1')
        ->and(DiskLayoutDiskMapper::backingDevice($lsblkFixture, '/mnt/data'))
        ->toBe('/dev/sdb1')
        ->and(DiskLayoutDiskMapper::backingDevice($lsblkFixture, '/var/lib/docker'))
        ->toBe('/dev/sda1');
});

it('returns null for empty disk_layout', function (): void {
    expect(DiskLayoutDiskMapper::backingDevice([], '/var/lib/docker/cache'))->toBeNull();
});

it('returns null when disk_layout is null', function (): void {
    expect(DiskLayoutDiskMapper::backingDevice(null, '/var/lib/docker/cache'))->toBeNull();
});

it('picks largest non-dm block device as system disk', function () use ($lsblkFixture): void {
    expect(DiskLayoutDiskMapper::systemDisk($lsblkFixture))->toBe('sda');
});

it('returns null when lsblk has no type=disk entry', function (): void {
    $layout = [
        'lsblk' => [
            ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
            ['name' => 'dm-0', 'size' => '50G', 'type' => 'lvm'],
        ],
        'findmnt' => [],
        'df' => [],
    ];

    expect(DiskLayoutDiskMapper::systemDisk($layout))->toBeNull();
});

it('excludes dm- devices from system disk', function (): void {
    $layout = [
        'lsblk' => [
            ['name' => 'dm-0', 'size' => '100G', 'type' => 'lvm'],
            ['name' => 'dm-1', 'size' => '200G', 'type' => 'lvm'],
        ],
        'findmnt' => [],
        'df' => [],
    ];

    expect(DiskLayoutDiskMapper::systemDisk($layout))->toBeNull();
});

it('compares same physical disk (partition vs whole disk)', function (): void {
    expect(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda1', '/dev/sda'))->toBeTrue()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda', '/dev/sda1'))->toBeTrue()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda', '/dev/sda'))->toBeTrue();
});

it('compares different physical disks', function (): void {
    expect(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda1', '/dev/sdb1'))->toBeFalse()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda1', '/dev/sdb'))->toBeFalse();
});

it('returns false when either device is null', function (): void {
    expect(DiskLayoutDiskMapper::samePhysicalDisk(null, '/dev/sda'))->toBeFalse()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk('/dev/sda', null))->toBeFalse()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk(null, null))->toBeFalse();
});

it('handles nvme-style partition naming', function (): void {
    expect(DiskLayoutDiskMapper::samePhysicalDisk('/dev/nvme0n1p2', '/dev/nvme0n1'))
        ->toBeTrue()
        ->and(DiskLayoutDiskMapper::samePhysicalDisk('/dev/nvme0n1p2', '/dev/nvme1n1'))
        ->toBeFalse();
});

it('handles real Proxmox LVM fixture', function (): void {
    $layout = [
        'lsblk' => [
            ['name' => 'sda', 'size' => '32G', 'type' => 'disk', 'children' => [
                ['name' => 'sda1', 'size' => '32G', 'type' => 'part'],
            ]],
            ['name' => 'dm-0', 'size' => '28G', 'type' => 'lvm'],
            ['name' => 'dm-1', 'size' => '4G', 'type' => 'lvm'],
        ],
        'findmnt' => [
            ['target' => '/', 'source' => '/dev/mapper/dm-0', 'fstype' => 'ext4', 'children' => [
                ['target' => '/var/lib/docker', 'source' => '/dev/mapper/dm-0', 'fstype' => 'ext4'],
            ]],
            ['target' => '/mnt/cache', 'source' => '/dev/mapper/dm-1', 'fstype' => 'ext4', 'children' => []],
        ],
        'df' => [],
    ];

    expect(DiskLayoutDiskMapper::systemDisk($layout))->toBe('sda')
        ->and(DiskLayoutDiskMapper::backingDevice($layout, '/var/lib/docker/cache'))
        ->toBe('/dev/mapper/dm-0')
        ->and(DiskLayoutDiskMapper::backingDevice($layout, '/mnt/cache'))
        ->toBe('/dev/mapper/dm-1');
});
