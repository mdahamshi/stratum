<?php

namespace Database\Factories;

use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiskUsageSnapshot>
 */
class DiskUsageSnapshotFactory extends Factory
{
    protected $model = DiskUsageSnapshot::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'mount_target' => '/mnt/data',
            'used_bytes' => fake()->numberBetween(1_000_000_000, 500_000_000_000),
            'total_bytes' => fake()->numberBetween(500_000_000_000, 2_000_000_000_000),
        ];
    }
}
