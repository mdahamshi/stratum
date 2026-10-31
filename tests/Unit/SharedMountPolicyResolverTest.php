<?php

use App\Enums\Policy;
use App\Models\StorageItem;
use App\Services\SharedMountPolicy;
use App\Services\SharedMountPolicyResolver;
use App\Services\StorageDiscovery\MountSourceResolver;

/**
 * Unit test for the shared-mount early step of the backup planner
 * (backup-model.md §1).
 *
 * Every `shared_remote` StorageItem is ASK by default (host-managed, review
 * pending); a personal `UserClassificationCorrection` (the override flag) is
 * the only thing that stands the gate down. No DB: unsaved models only.
 */
$resolver = new SharedMountPolicyResolver;

it('ASKs a shared mount whose source host resolves, with the host-managed review-pending reason', function () use ($resolver): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt);

    expect($decision)->toBeInstanceOf(SharedMountPolicy::class)
        ->and($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount from home-nas — host-managed; review pending — prefer backing up at the host, or mark this path Persistent to include it here');
});

it('ASKs a shared mount for every shared_remote fstype', function () use ($resolver): void {
    foreach (MountSourceResolver::SHARED_REMOTE_FSTYPES as $fstype) {
        $source = match ($fstype) {
            'cifs', 'smb2', 'smb3' => '//office.lan/tank',
            'fuse.sshfs' => 'backup@home-nas:/tank',
            default => 'home-nas:/tank/data',
        };

        $findmnt = [
            ['target' => '/mnt/tank', 'source' => $source, 'fstype' => $fstype, 'options' => 'rw'],
        ];

        $item = new StorageItem([
            'mount_path' => '/data',
            'host_path' => '/mnt/tank/data',
            'mount_scope' => 'shared_remote',
        ]);

        $decision = $resolver->resolve($item, $findmnt);

        expect($decision)->toBeInstanceOf(SharedMountPolicy::class)
            ->and($decision->policy)->toBe(Policy::ASK)
            ->and($decision->reason)->toContain('host-managed; review pending');
    }
});

it('ASKs a shared mount whose source host cannot be resolved, with the hostless reason', function () use ($resolver): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => '', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, $findmnt);

    expect($decision)->toBeInstanceOf(SharedMountPolicy::class)
        ->and($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount — host-managed; review pending — prefer backing up at the host, or mark this path Persistent to include it here');
});

it('ASKs a shared mount even when the server has no findmnt table at all', function () use ($resolver): void {
    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    $decision = $resolver->resolve($item, []);

    expect($decision)->toBeInstanceOf(SharedMountPolicy::class)
        ->and($decision->policy)->toBe(Policy::ASK)
        ->and($decision->reason)->toBe('shared mount — host-managed; review pending — prefer backing up at the host, or mark this path Persistent to include it here');
});

it('returns null when the personal-correction override flag is passed', function () use ($resolver): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
        'mount_scope' => 'shared_remote',
    ]);

    expect($resolver->resolve($item, $findmnt, true))->toBeNull();
});

it('returns null for a local mount so the normal matrix lookup applies', function () use ($resolver): void {
    $findmnt = [
        ['target' => '/mnt/zfs', 'source' => 'zpool/data', 'fstype' => 'zfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/zfs/data',
        'mount_scope' => 'local',
    ]);

    expect($resolver->resolve($item, $findmnt))->toBeNull();
});

it('returns null for a mount with no recorded mount_scope', function () use ($resolver): void {
    $findmnt = [
        ['target' => '/mnt/tank', 'source' => 'home-nas:/tank/data', 'fstype' => 'nfs', 'options' => 'rw'],
    ];

    $item = new StorageItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/tank/data',
    ]);

    expect($resolver->resolve($item, $findmnt))->toBeNull();
});
