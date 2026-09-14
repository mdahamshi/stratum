<?php

namespace Database\Factories;

use App\Models\StorageItem;
use App\Models\StorageItemSizeSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StorageItemSizeSnapshot>
 */
class StorageItemSizeSnapshotFactory extends Factory
{
    protected $model = StorageItemSizeSnapshot::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'storage_item_id' => StorageItem::factory(),
            'size_bytes' => fake()->numberBetween(1_000_000, 100_000_000_000),
        ];
    }
}
