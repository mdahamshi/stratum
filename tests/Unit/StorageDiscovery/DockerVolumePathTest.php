<?php

use App\Services\StorageDiscovery\DockerVolumePath;

it('derives the volume name from the volume directory itself', function (): void {
    expect(DockerVolumePath::volumeName('/var/lib/docker/volumes/app_data'))->toBe('app_data');
});

it('derives the volume name from the _data directory', function (): void {
    expect(DockerVolumePath::volumeName('/var/lib/docker/volumes/app_data/_data'))->toBe('app_data');
});

it('returns null for a deeper subpath below _data', function (): void {
    expect(DockerVolumePath::volumeName('/var/lib/docker/volumes/app_data/_data/sub'))->toBeNull();
});

it('returns null for a path outside Docker volume storage', function (): void {
    expect(DockerVolumePath::volumeName('/mnt/data'))->toBeNull();
});
