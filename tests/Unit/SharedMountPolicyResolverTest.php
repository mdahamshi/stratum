<?php

use App\Enums\Policy;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\SharedMountPolicy;
use App\Services\SharedMountPolicyResolver;
use Illuminate\Support\Collection;

/**
 * Unit test for the shared-mount early step of the backup planner
 * (backup-model.md §1).
 *
 * The findmnt fixtures are the real `findmnt -J` shapes recorded by
 * StorageDiscovery (same entries as MountScopeDetectorTest): a shared_remote
 * StorageItem's `host_path` is the LOCAL bind path the container mounts
 * through, and the mount SOURCE that says whose data it is lives on the
 * findmnt entry covering that path.
 *
 * No DB: unsaved models only (Server/StorageItem), so this is a pure-function
 * test of every shared_remote × owner-known / owner-external / unresolvable arm.
 */

// The user's own servers — 'Home' is the planned server, 'home-nas' exports the share.
$ownerServers = new Collection([
    new Server(['name' => 'Home', 'hostname' => 'home-nas']),
    new Server(['name' => 'Office', 'hostname' => 'office.lan']),
]);

$nfsFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/data', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
    ]],
];

$cifsFindmnt = [
    ['target' => '/mnt/smb', 'source' => '//office.lan/tank', 'fstype' => 'cifs', 'options' => 'rw,vers=3.0'],
];

$sshfsFindmnt = [
    ['target' => '/mnt/ssh', 'source' => 'backup@home-nas:/tank', 'fstype' => 'fuse.sshfs', 'options' => 'rw'],
];

// findmnt often reports sshfs in the UNC form instead of the user@host:/path one.
$sshfsUncFindmnt = [
    ['target' => '/mnt/ssh', 'source' => '//backup@home-nas/tank', 'fstype' => 'fuse.sshfs', 'options' => 'rw'],
];

$localFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
        ['target' => '/mnt/zfs', 'source' => 'zpool/data', 'fstype' => 'zfs', 'options' => 'rw,xattr'],
    ]],
];

$resolver = new SharedMountPolicyResolver;

it('EXCLUDEs an NFS share whose source host is a Stratum server, matched on hostname', function () use ($resolver, $nfsFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $nfsFindmnt, $ownerServers);

    expect($decision)->toBeInstanceOf(SharedMountPolicy::class)
        ->and($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from home-nas, backed up at owner');
});

it('EXCLUDEs a CIFS share whose source host is a Stratum server, matched on name', function () use ($resolver, $cifsFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/media',
        'host_path' => '/mnt/smb',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $cifsFindmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from office.lan, backed up at owner');
});

it('EXCLUDEs an sshfs share in the user@host:/path source form', function () use ($resolver, $sshfsFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/backup',
        'host_path' => '/mnt/ssh',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $sshfsFindmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from home-nas, backed up at owner');
});

it('EXCLUDEs an sshfs share reported in the //user@host/path source form', function () use ($resolver, $sshfsUncFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/backup',
        'host_path' => '/mnt/ssh',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $sshfsUncFindmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from home-nas, backed up at owner');
});

it('ASKS for an NFS share exported by a host that is not a Stratum server', function () use ($resolver, $ownerServers): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'nas.example.net:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared from nas.example.net, source is not a Stratum server');
});

it('ASKs, never EXCLUDEs, when the share has no findmnt entry to resolve a source from', function () use ($resolver, $localFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $localFindmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount, source host unresolved — review pending');
});

it('ASKs, never EXCLUDEs, when the server has no findmnt table at all', function () use ($resolver, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, [], $ownerServers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount, source host unresolved — review pending');
});

it('ASKs, never EXCLUDEs, when the findmnt entry carries an empty source string', function () use ($resolver, $ownerServers): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => '', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount, source host unresolved — review pending');
});

it('ASKs for a share whose source host only PARTIALLY matches a server name', function () use ($resolver): void {
    // 'nas' must not claim 'nas01' — full-string equality, never a substring.
    $servers = new Collection([
        new Server(['name' => 'nas', 'hostname' => 'nas']),
    ]);

    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'nas01:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt, $servers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared from nas01, source is not a Stratum server');
});

it('ASKs for a share whose source host is a PREFIX of a server name', function () use ($resolver): void {
    // The other substring direction: a source of 'nas' must not claim a server
    // merely named 'nas01-backup' — an EXCLUDE here silently drops the bytes.
    $servers = new Collection([
        new Server(['name' => 'nas01-backup', 'hostname' => 'nas01-backup.lan']),
    ]);

    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'nas:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt, $servers);

    expect($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared from nas, source is not a Stratum server');
});

it('matches the source host case-insensitively against a server hostname', function () use ($resolver, $nfsFindmnt): void {
    $servers = new Collection([
        new Server(['name' => 'Storage', 'hostname' => 'HOME-NAS']),
    ]);

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $nfsFindmnt, $servers);

    expect($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from home-nas, backed up at owner');
});

it('picks the deepest findmnt target when mounts are nested', function () use ($resolver, $ownerServers): void {
    // /mnt is a local ext4 mount; the shared nfs export is mounted at /mnt/tank.
    $findmnt = [
        ['target' => '/mnt', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
            ['target' => '/mnt/tank', 'source' => 'home-nas:/tank', 'fstype' => 'nfs', 'options' => 'rw'],
        ]],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/photos',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt, $ownerServers);

    expect($decision->policy)->toBe(Policy::EXCLUDE)
        ->and($decision->reason)->toBe('shared from home-nas, backed up at owner');
});

it('returns null for a local mount so the normal matrix lookup applies', function () use ($resolver, $localFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/zfs/data',
        'mount_scope' => 'local',
    ]);

    expect($resolver->resolve($item, $localFindmnt, $ownerServers))->toBeNull();
});

it('returns null for a mount with no recorded mount_scope', function () use ($resolver, $nfsFindmnt, $ownerServers): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
    ]);

    expect($resolver->resolve($item, $nfsFindmnt, $ownerServers))->toBeNull();
});
