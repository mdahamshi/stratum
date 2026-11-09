<?php

use App\Enums\MountType;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Verification\VolumeRestoredRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('returns true when application owns a matching VOLUME item', function (): void {
    $app = Application::factory()->create();
    $item = StorageItem::factory()->forApplication($app, 'foo', '/data')->asDockerVolume()->create();

    expect(VolumeRestoredRule::isRestored($app, collect([$item]), ['/var/lib/docker/volumes/foo/_data']))->toBeTrue();
});

it('returns false for a BIND item whose host_path is in the snapshot', function (): void {
    $app = Application::factory()->create();
    $item = StorageItem::factory()->forApplication($app, 'bar', '/data')->create([
        'mount_type' => MountType::BIND,
        'host_path' => '/some/host/path',
        'docker_volume_name' => 'bar',
    ]);

    expect(VolumeRestoredRule::isRestored($app, collect([$item]), ['/var/lib/docker/volumes/bar/_data']))->toBeFalse();
});

it('returns false for a VOLUME item with a null docker_volume_name', function (): void {
    $app = Application::factory()->create();
    $item = StorageItem::factory()->forApplication($app, 'baz', '/data')->create([
        'mount_type' => MountType::VOLUME,
        'docker_volume_name' => null,
    ]);

    expect(VolumeRestoredRule::isRestored($app, collect([$item]), ['/var/lib/docker/volumes/baz/_data']))->toBeFalse();
});

it('returns false for a VOLUME item whose _data path is absent', function (): void {
    $app = Application::factory()->create();
    $item = StorageItem::factory()->forApplication($app, 'qux', '/data')->asDockerVolume()->create();

    expect(VolumeRestoredRule::isRestored($app, collect([$item]), ['/var/lib/docker/volumes/other/_data']))->toBeFalse();
});
