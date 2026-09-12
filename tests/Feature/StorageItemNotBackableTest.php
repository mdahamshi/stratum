<?php

use App\Models\StorageItem;
use Illuminate\Support\Facades\DB;

it('factory default is false and raw DB value is 0', function (): void {
    $item = StorageItem::factory()->create();

    $item->refresh();

    expect($item->is_not_backable)->toBeFalse()
        ->and(DB::table('storage_items')->where('id', $item->id)->value('is_not_backable'))->toBe(0);
});

it('explicitly true round-trips through boolean cast and persists', function (): void {
    $item = StorageItem::factory()->create(['is_not_backable' => true]);

    $item->refresh();

    expect($item->is_not_backable)->toBeTrue()
        ->and(DB::table('storage_items')->where('id', $item->id)->value('is_not_backable'))->toBe(1);
});

it('reading a freshly-refreshed model returns bool not int', function (): void {
    $item = StorageItem::factory()->create(['is_not_backable' => true]);

    $item->refresh();

    expect($item->is_not_backable)->toBeBool();
});
