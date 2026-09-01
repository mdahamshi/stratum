<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StorageItem>
 */
class StorageItemFactory extends Factory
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
            'application_id' => null,
            'name' => fake()->unique()->word().'_data',
            'mount_path' => '/data',
            'size_bytes' => fake()->numberBetween(1_000_000, 100_000_000_000),
        ];
    }

    /**
     * Indicate a specifically named data volume for a given application.
     */
    public function forApplication(Application $application, string $name, string $mountPath): static
    {
        return $this->state(fn (array $attributes) => [
            'application_id' => $application->getKey(),
            'name' => $name,
            'mount_path' => $mountPath,
        ]);
    }
}
