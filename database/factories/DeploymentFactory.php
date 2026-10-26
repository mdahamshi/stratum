<?php

namespace Database\Factories;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Restore;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'restore_id' => Restore::factory(),
            'project' => 'project-'.Str::random(8),
            'status' => DeploymentStatus::PENDING,
            'phase' => null,
            'deploy_path' => null,
            'error' => null,
            'log_tail' => null,
            'started_at' => null,
            'completed_at' => null,
        ];
    }
}
