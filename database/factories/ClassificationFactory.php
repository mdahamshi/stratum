<?php

namespace Database\Factories;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Classification>
 */
class ClassificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'storage_item_id' => StorageItem::factory(),
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'Persistent application data',
        ];
    }

    /**
     * Build a PERSISTENT / CONFIDENT classification.
     */
    public function persistent(): static
    {
        return $this->state(fn (array $attributes) => [
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
            'confidence' => 99,
            'reason' => 'CONFIDENT via curated rule: persistent',
        ]);
    }

    /**
     * Build a DERIVED / CONFIDENT classification.
     */
    public function derived(): static
    {
        return $this->state(fn (array $attributes) => [
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
            'confidence' => 98,
            'reason' => 'Known cache path',
        ]);
    }

    /**
     * Build a DERIVED / LIKELY classification (heuristic match).
     */
    public function likely(): static
    {
        return $this->state(fn (array $attributes) => [
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::LIKELY,
            'confidence' => 60,
            'reason' => 'LIKELY via heuristic pattern: cache',
        ]);
    }

    /**
     * Build an unresolved classification (tier UNKNOWN).
     */
    public function unresolved(): static
    {
        return $this->state(fn (array $attributes) => [
            'data_nature' => DataNature::UNRESOLVED,
            'tier' => Tier::UNKNOWN,
            'confidence' => 42,
            'reason' => 'No signal on what this data is',
        ]);
    }
}
