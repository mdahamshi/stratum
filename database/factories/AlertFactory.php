<?php

namespace Database\Factories;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\StorageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Alert>
 */
class AlertFactory extends Factory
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
            'alert_type' => AlertType::VOLUME_GROWTH,
            'storage_item_id' => null,
            'message' => 'Volume growth detected: 1.2 GB over 24 hours (threshold: 1 GB)',
            'context' => [
                'growth_bytes' => 1288490188,
                'window_hours' => 24,
                'used_pct' => 75,
                'mount' => '/var/lib/docker/volumes/data',
                'contributions' => [
                    ['label' => 'database', 'growth_bytes' => 805306368],
                    ['label' => 'logs', 'growth_bytes' => 483183820],
                ],
            ],
            'dedup_key' => 'volume_growth:'.fake()->uuid(),
        ];
    }

    /**
     * Build a disk usage alert.
     */
    public function diskUsage(): static
    {
        return $this->state(fn (array $attributes) => [
            'alert_type' => AlertType::DISK_USAGE,
            'message' => 'Disk usage at 92% on /dev/nvme0n1p2 (threshold: 90%)',
            'context' => [
                'growth_bytes' => null,
                'window_hours' => null,
                'used_pct' => 92,
                'mount' => '/',
                'contributions' => [],
            ],
            'dedup_key' => 'disk_usage:'.fake()->uuid(),
        ]);
    }

    /**
     * Build an alert with a storage item.
     */
    public function withStorageItem(): static
    {
        return $this->state(fn (array $attributes) => [
            'storage_item_id' => StorageItem::factory(),
        ]);
    }
}
