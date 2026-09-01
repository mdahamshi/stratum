<?php

namespace Database\Factories;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VerificationRun>
 */
class VerificationRunFactory extends Factory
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
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'rto_seconds' => fake()->numberBetween(120, 600),
            'started_at' => now()->subMinutes(5),
            'completed_at' => now(),
            'results' => [
                'health_check' => 'healthy',
            ],
        ];
    }

    /**
     * Build a failed run.
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => VerificationRunStatus::FAILED,
            'rto_seconds' => null,
            'completed_at' => null,
            'results' => [
                'health_check' => 'unhealthy',
            ],
        ]);
    }
}
