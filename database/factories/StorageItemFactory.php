<?php

namespace Database\Factories;

use App\Enums\MountType;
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
            'docker_volume_name' => null,
            'mount_type' => MountType::BIND,
            'size_bytes' => fake()->numberBetween(1_000_000, 100_000_000_000),
            'is_not_backable' => false,
            'mount_scope' => 'local',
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

    /**
     * Indicate a Docker named volume mount (`Type: "volume"`).
     */
    public function asDockerVolume(): static
    {
        return $this->state(fn (array $attributes) => [
            'mount_type' => MountType::VOLUME,
            'docker_volume_name' => $attributes['name'] ?? null,
        ]);
    }

    /**
     * Indicate a Docker tmpfs mount (`Type: "tmpfs"`, no host-side path).
     */
    public function asTmpfs(): static
    {
        return $this->state(fn (array $attributes) => ['mount_type' => MountType::TMPFS]);
    }
}
