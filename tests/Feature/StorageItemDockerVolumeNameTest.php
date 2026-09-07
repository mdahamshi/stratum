<?php

use App\Models\StorageItem;
use Illuminate\Support\Facades\DB;

it('round-trips docker_volume_name as a plain nullable string column', function (): void {
    $item = StorageItem::factory()->create(['docker_volume_name' => 'pgdata']);

    $item->refresh();

    expect($item->docker_volume_name)->toBe('pgdata')
        ->and(DB::table('storage_items')->where('id', $item->id)->value('docker_volume_name'))->toBe('pgdata');
});

it('leaves docker_volume_name null for bind, tmpfs, and non-docker items', function (): void {
    $bind = StorageItem::factory()->create(['mount_type' => 'bind']);
    $tmpfs = StorageItem::factory()->create(['mount_type' => 'tmpfs']);
    $plain = StorageItem::factory()->create(['mount_type' => null]);

    $bind->refresh();
    $tmpfs->refresh();
    $plain->refresh();

    expect($bind->docker_volume_name)->toBeNull()
        ->and($tmpfs->docker_volume_name)->toBeNull()
        ->and($plain->docker_volume_name)->toBeNull();
});
