<?php

use App\Enums\MountType;
use App\Models\StorageItem;
use Illuminate\Support\Facades\DB;

it('round-trips mount_type through the enum cast, stored as a plain string column', function (): void {
    $item = StorageItem::factory()->create(['mount_type' => 'volume']);

    $item->refresh();

    expect($item->mount_type)->toBe(MountType::VOLUME)
        ->and(DB::table('storage_items')->where('id', $item->id)->value('mount_type'))->toBe('volume');
});

it('leaves mount_type null when not set, like non-docker storage items', function (): void {
    $item = StorageItem::factory()->create(['mount_type' => null]);

    $item->refresh();

    expect($item->mount_type)->toBeNull()
        ->and(DB::table('storage_items')->where('id', $item->id)->value('mount_type'))->toBeNull();
});
