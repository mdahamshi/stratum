<?php

use App\Services\StorageDiscovery\MountSourceResolver;

/**
 * Unit test for the findmnt source reader behind the shared-mount gate.
 *
 * Fixtures are the real `findmnt -J` source strings for the shared-remote
 * fstypes (same entries as MountScopeDetectorTest): nfs/nfs4 report
 * `host:/path`, cifs/smb report `//host/share`, and sshfs shows up as either
 * `user@host:/path` or the UNC form `//user@host/path`.
 */
it('reads the host out of an nfs source', function (): void {
    expect(MountSourceResolver::hostFrom('192.168.1.100:/tank/data'))->toBe('192.168.1.100')
        ->and(MountSourceResolver::hostFrom('nas.example.net:/export'))->toBe('nas.example.net');
});

it('reads the host out of a cifs/smb UNC source', function (): void {
    expect(MountSourceResolver::hostFrom('//nas01/tank'))->toBe('nas01')
        ->and(MountSourceResolver::hostFrom('//nas01/tank/data'))->toBe('nas01');
});

it('strips the login prefix from an sshfs user@host source', function (): void {
    expect(MountSourceResolver::hostFrom('backup@nas01:/tank'))->toBe('nas01')
        ->and(MountSourceResolver::hostFrom('//backup@nas01/tank'))->toBe('nas01');
});

it('returns null for a source with no host in it', function (): void {
    expect(MountSourceResolver::hostFrom(''))->toBeNull()
        ->and(MountSourceResolver::hostFrom('   '))->toBeNull()
        ->and(MountSourceResolver::hostFrom('//'))->toBeNull()
        ->and(MountSourceResolver::hostFrom('/tank/data'))->toBeNull()
        ->and(MountSourceResolver::hostFrom('backup@'))->toBeNull();
});

it('reads the fstype and source of the findmnt entry backing a host path', function (): void {
    $findmnt = [
        ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
            ['target' => '/mnt/tank', 'source' => 'nas01:/tank', 'fstype' => 'nfs', 'options' => 'rw'],
        ]],
    ];

    expect(MountSourceResolver::backing($findmnt, '/mnt/tank/photos'))
        ->toBe(['fstype' => 'nfs', 'source' => 'nas01:/tank']);
});

it('picks the deepest backing mount when targets are nested', function (): void {
    $findmnt = [
        ['target' => '/mnt', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'options' => 'rw', 'children' => [
            ['target' => '/mnt/tank', 'source' => 'nas01:/tank', 'fstype' => 'nfs', 'options' => 'rw', 'children' => [
                ['target' => '/mnt/tank/scratch', 'source' => '//nas01/scratch', 'fstype' => 'cifs', 'options' => 'rw'],
            ]],
        ]],
    ];

    expect(MountSourceResolver::backing($findmnt, '/mnt/tank/scratch/tmp'))
        ->toBe(['fstype' => 'cifs', 'source' => '//nas01/scratch'])
        ->and(MountSourceResolver::backing($findmnt, '/mnt/tank/photos'))
        ->toBe(['fstype' => 'nfs', 'source' => 'nas01:/tank']);
});

it('does not match a sibling mount with a shared path prefix', function (): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'nas01:/tank', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    // /mnt/tankette is NOT inside /mnt/tank — a prefix, not a path boundary.
    expect(MountSourceResolver::backing($findmnt, '/mnt/tankette/photos'))->toBeNull();
});

it('returns null for a null host path or an empty findmnt table', function (): void {
    expect(MountSourceResolver::backing([], '/mnt/tank'))->toBeNull()
        ->and(MountSourceResolver::backing([
            ['target' => '/mnt/tank', 'source' => 'nas01:/tank', 'fstype' => 'nfs'],
        ], null))->toBeNull();
});

it('ignores the autofs trigger when a real mount shares its target', function (): void {
    $findmnt = [
        ['target' => '/mnt/photos', 'source' => 'systemd-1', 'fstype' => 'autofs', 'options' => 'rw'],
        ['target' => '/mnt/photos', 'source' => 'pve.l:/mmd_server/data/photos', 'fstype' => 'nfs4', 'options' => 'rw'],
    ];

    expect(MountSourceResolver::backing($findmnt, '/mnt/photos'))
        ->toBe(['fstype' => 'nfs4', 'source' => 'pve.l:/mmd_server/data/photos']);

    $autofsOnly = [
        ['target' => '/mnt/photos', 'source' => 'systemd-1', 'fstype' => 'autofs', 'options' => 'rw'],
    ];

    expect(MountSourceResolver::backing($autofsOnly, '/mnt/photos'))->toBeNull();
});
