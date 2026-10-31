<?php

use App\Contracts\ServerExecutor;
use App\Services\StorageDiscoveryService;

/**
 * Unit test for mount_scope derivation from findmnt fstype.
 *
 * Maps fstype values to mount_scope per classification-model.md §2.1:
 *   nfs, nfs4, cifs, smb2, smb3, 9p, virtiofs, fuse.sshfs → shared_remote
 *   everything else (zfs, ext4, xfs, btrfs, tmpfs, ...) → local
 */
function createService(): StorageDiscoveryService
{
    return new StorageDiscoveryService(Mockery::mock(ServerExecutor::class));
}

function invokeMountScopeFor(StorageDiscoveryService $service, ?string $hostPath, array $findmnt): string
{
    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('mountScopeFor');

    return $method->invoke($service, $hostPath, $findmnt);
}

$sharedRemoteFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/mnt/nfs-share', 'source' => '192.168.1.100:/export', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
        ['target' => '/mnt/nfs4-share', 'source' => '192.168.1.100:/export', 'fstype' => 'nfs4', 'options' => 'rw,vers=4'],
        ['target' => '/mnt/smb-share', 'source' => '//server/share', 'fstype' => 'cifs', 'options' => 'rw,vers=3.0'],
        ['target' => '/mnt/smb2-share', 'source' => '//server/share', 'fstype' => 'smb2', 'options' => 'rw,vers=2.0'],
        ['target' => '/mnt/smb3-share', 'source' => '//server/share', 'fstype' => 'smb3', 'options' => 'rw,vers=3.0'],
        ['target' => '/mnt/9p-share', 'source' => 'virtiofs', 'fstype' => '9p', 'options' => 'rw,trans=virtio'],
        ['target' => '/mnt/virtiofs', 'source' => 'virtiofs', 'fstype' => 'virtiofs', 'options' => 'rw'],
        ['target' => '/mnt/sshfs', 'source' => 'user@host:/path', 'fstype' => 'fuse.sshfs', 'options' => 'rw'],
    ]],
];

$localFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime'],
        ['target' => '/mnt/zfs-pool', 'source' => 'zpool/data', 'fstype' => 'zfs', 'options' => 'rw,xattr'],
        ['target' => '/mnt/btrfs-vol', 'source' => '/dev/sdb1', 'fstype' => 'btrfs', 'options' => 'rw,relatime'],
        ['target' => '/mnt/xfs-vol', 'source' => '/dev/sdc1', 'fstype' => 'xfs', 'options' => 'rw,relatime'],
        ['target' => '/dev/shm', 'source' => 'tmpfs', 'fstype' => 'tmpfs', 'options' => 'rw,nosuid,nodev'],
    ]],
];

$nestedFindmnt = [
    ['target' => '/mnt', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/mnt/nfs', 'source' => '192.168.1.100:/export', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
    ]],
];

$caseInsensitiveFindmnt = [
    ['target' => '/mnt/nfs', 'source' => '192.168.1.100:/export', 'fstype' => 'NFS', 'options' => 'rw'],
    ['target' => '/mnt/cifs', 'source' => '//server/share', 'fstype' => 'CIFS', 'options' => 'rw'],
    ['target' => '/mnt/smb3', 'source' => '//server/share', 'fstype' => 'SMB3', 'options' => 'rw'],
];

it('maps shared remote filesystems to shared_remote mount_scope', function () use ($sharedRemoteFindmnt): void {
    $service = createService();

    expect(invokeMountScopeFor($service, '/mnt/nfs-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/nfs4-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/smb-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/smb2-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/smb3-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/9p-share/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/virtiofs/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/sshfs/data', $sharedRemoteFindmnt))->toBe('shared_remote');
    // Nested paths
    expect(invokeMountScopeFor($service, '/mnt/nfs-share/nested/path', $sharedRemoteFindmnt))->toBe('shared_remote');
});

it('maps local filesystems to local mount_scope', function () use ($localFindmnt): void {
    $service = createService();

    expect(invokeMountScopeFor($service, '/var/lib/docker/volumes/test/_data', $localFindmnt))->toBe('local');
    expect(invokeMountScopeFor($service, '/mnt/zfs-pool/data', $localFindmnt))->toBe('local');
    expect(invokeMountScopeFor($service, '/mnt/btrfs-vol/data', $localFindmnt))->toBe('local');
    expect(invokeMountScopeFor($service, '/mnt/xfs-vol/data', $localFindmnt))->toBe('local');
    // tmpfs mounts keep existing is_tmpfs semantics — mount_scope is still local
    expect(invokeMountScopeFor($service, '/dev/shm/something', $localFindmnt))->toBe('local');
});

it('returns local for unknown host paths', function () use ($localFindmnt): void {
    $service = createService();

    // Path not in findmnt
    expect(invokeMountScopeFor($service, '/mnt/unknown/path', $localFindmnt))->toBe('local');
    // Null host path (volume mount)
    expect(invokeMountScopeFor($service, null, $localFindmnt))->toBe('local');
    // Empty findmnt
    expect(invokeMountScopeFor($service, '/mnt/something', []))->toBe('local');
});

it('matches deepest mount target first (longest prefix)', function () use ($nestedFindmnt): void {
    $service = createService();

    // Path under /mnt/nfs should match nfs mount (shared_remote)
    expect(invokeMountScopeFor($service, '/mnt/nfs/data', $nestedFindmnt))->toBe('shared_remote');
    // Path directly under /mnt should match ext4 mount (local)
    expect(invokeMountScopeFor($service, '/mnt/local-data', $nestedFindmnt))->toBe('local');
});

it('is case-insensitive for fstype matching', function () use ($caseInsensitiveFindmnt): void {
    $service = createService();

    expect(invokeMountScopeFor($service, '/mnt/nfs/data', $caseInsensitiveFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/cifs/data', $caseInsensitiveFindmnt))->toBe('shared_remote');
    expect(invokeMountScopeFor($service, '/mnt/smb3/data', $caseInsensitiveFindmnt))->toBe('shared_remote');
});

it('derives shared_remote when an autofs trigger shadows the real mount', function (): void {
    $findmnt = [
        ['target' => '/mnt/photos', 'source' => 'systemd-1', 'fstype' => 'autofs', 'options' => 'rw'],
        ['target' => '/mnt/photos', 'source' => 'pve.l:/mmd_server/data/photos', 'fstype' => 'nfs4', 'options' => 'rw'],
    ];

    $service = createService();

    expect(invokeMountScopeFor($service, '/mnt/photos/data', $findmnt))->toBe('shared_remote');

    $autofsOnly = [
        ['target' => '/mnt/photos', 'source' => 'systemd-1', 'fstype' => 'autofs', 'options' => 'rw'],
    ];

    expect(invokeMountScopeFor($service, '/mnt/photos/data', $autofsOnly))->toBe('local');
});
