<?php

use App\Services\StorageDiscovery\MountTypeDetector;

$tmpfsLayout = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime'],
        ['target' => '/dev/shm', 'source' => 'tmpfs', 'fstype' => 'tmpfs', 'options' => 'rw,nosuid,nodev'],
    ]],
];

it('treats docker tmpfs mounts as tmpfs outright', function (): void {
    $detected = MountTypeDetector::detect('tmpfs', '', null);

    expect($detected)->toBeTrue();
});

it('is false for a volume mount on an ext4-backed host path', function () use ($tmpfsLayout): void {
    $detected = MountTypeDetector::detect('volume', '/var/lib/docker/volumes/jellyfin_config/_data', $tmpfsLayout);

    expect($detected)->toBeFalse();
});

it('detects a bind mount of a host tmpfs via findmnt', function () use ($tmpfsLayout): void {
    $detected = MountTypeDetector::detect('bind', '/dev/shm', $tmpfsLayout);

    expect($detected)->toBeTrue();
});

it('detects a path nested inside a host tmpfs mount', function () use ($tmpfsLayout): void {
    $detected = MountTypeDetector::detect('bind', '/dev/shm/containers/jobs', $tmpfsLayout);

    expect($detected)->toBeTrue();
});

it('walks nested findmnt children to find the backing filesystem', function (): void {
    $layout = [
        ['target' => '/mnt', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'children' => [
            ['target' => '/mnt/scratch', 'source' => 'tmpfs', 'fstype' => 'tmpfs'],
        ]],
    ];

    $detected = MountTypeDetector::detect('bind', '/mnt/scratch/work', $layout);

    expect($detected)->toBeTrue();
});

it('is false when there is no findmnt data at all', function (): void {
    expect(MountTypeDetector::detect('bind', '/mnt/media/jellyfin', null))->toBeFalse()
        ->and(MountTypeDetector::detect('volume', '/var/lib/docker/volumes/x/_data', []))->toBeFalse();
});

it('does not mistake a sibling mount for a tmpfs backing path', function () use ($tmpfsLayout): void {
    $detected = MountTypeDetector::detect('volume', '/var/lib/docker/volumes/x/_data', $tmpfsLayout);

    expect($detected)->toBeFalse();
});
