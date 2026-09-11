<?php

namespace Database\Factories;

use App\Models\BackupPlan;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupPlan>
 */
class BackupPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'previous_plan_id' => null,
            'name' => fake()->optional()->word(),
            'total_size_bytes' => fake()->numberBetween(100_000_000, 500_000_000_000),
            'required_size_bytes' => fake()->numberBetween(50_000_000, 300_000_000_000),
            'excluded_size_bytes' => fake()->numberBetween(0, 100_000_000_000),
            'review_size_bytes' => fake()->numberBetween(0, 50_000_000_000),
            'unknown_size_bytes' => fake()->numberBetween(0, 50_000_000_000),
            'generated_at' => now(),
            'schedule_enabled' => true,
            'schedule_cron' => '0 2 * * *',
            'schedule_timezone' => null,
        ];
    }

    /**
     * Chain this plan off a previous one so the diff chain is queryable.
     */
    public function after(BackupPlan $previous): static
    {
        return $this->state(fn (array $attributes) => [
            'server_id' => $previous->server_id,
            'previous_plan_id' => $previous->id,
            'generated_at' => $previous->generated_at?->addDay(),
        ]);
    }
}
