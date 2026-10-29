<?php

namespace Database\Factories;

use App\Models\BackupDestination;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupDestination>
 */
class BackupDestinationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->company(),
            'driver' => fake()->randomElement(['s3', 'b2', 'r2', 'wasabi', 'minio', 'hetzner', 'rustfs']),
            'endpoint' => fake()->url(),
            'bucket' => fake()->word(),
            'region' => fake()->optional()->randomElement(['us-east-1', 'eu-central-1']),
            'access_key' => fake()->bothify('???#####'),
            'secret_key' => fake()->bothify('???###???###'),
            'repository' => 'rest:'.fake()->domainName(),
            'repository_password' => fake()->optional()->password(32),
            'keep_daily' => 7,
            'keep_weekly' => 4,
            'keep_monthly' => 12,
        ];
    }
}
