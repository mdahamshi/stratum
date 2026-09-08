<?php

namespace Database\Factories;

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\StorageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPlanItem>
 */
class BackupPlanItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_id' => BackupPlan::factory(),
            'storage_item_id' => StorageItem::factory(),
            'classification_id' => Classification::factory(),
            'policy' => Policy::REQUIRED,
            'included' => true,
            'size_bytes' => fake()->numberBetween(1_000_000, 100_000_000_000),
            'reason' => 'PERSISTENT / CONFIDENT — persistent application data',
        ];
    }

    /**
     * Build an item that carries an EXCLUDE policy.
     */
    public function excluded(): static
    {
        return $this->state(fn (array $attributes) => [
            'policy' => Policy::EXCLUDE,
            'included' => false,
            'reason' => 'DERIVED / CONFIDENT — known cache path',
        ]);
    }

    /**
     * Build an item that carries an ASK policy (UNKNOWN / UNRESOLVED).
     */
    public function ask(): static
    {
        return $this->state(fn (array $attributes) => [
            'policy' => Policy::ASK,
            'included' => false,
            'reason' => 'UNRESOLVED / UNKNOWN — no rule matched',
        ]);
    }
}
