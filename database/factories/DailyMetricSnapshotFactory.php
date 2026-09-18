<?php

namespace Database\Factories;

use App\Models\DailyMetricSnapshot;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DailyMetricSnapshot>
 */
class DailyMetricSnapshotFactory extends Factory
{
    protected $model = DailyMetricSnapshot::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'recorded_at' => now(),
            'classified_items' => fake()->numberBetween(0, 1000),
            'unknown_items' => fake()->numberBetween(0, 100),
            'unknown_bytes' => fake()->numberBetween(0, 1000000000),
            'included_bytes' => fake()->numberBetween(0, 1000000000),
            'excluded_bytes' => fake()->numberBetween(0, 1000000000),
            'restores_total' => fake()->numberBetween(0, 100),
            'restores_failed' => fake()->numberBetween(0, 20),
            'verification_runs_total' => fake()->numberBetween(0, 100),
            'verification_runs_failed' => fake()->numberBetween(0, 20),
            'avg_rto_seconds' => fake()->numberBetween(0, 7200),
            'first_backup_seconds' => fake()->numberBetween(0, 86400),
        ];
    }
}
