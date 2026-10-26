<?php

namespace Database\Factories;

use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Restore>
 */
class RestoreFactory extends Factory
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
            'backup_id' => Backup::factory(),
            'status' => RestoreStatus::COMPLETED,
            'restore_databases' => false,
            'restore_persistent' => true,
            'deploy_after_restore' => false,
            'target_path' => '/mnt/restored-app-'.fake()->unique()->numerify('#####'),
            'started_at' => now()->subMinutes(20),
            'completed_at' => now(),
        ];
    }

    /**
     * Set the target server for cross-host restore (migration).
     */
    public function withTargetServer(?Server $server = null): static
    {
        if ($server !== null) {
            return $this->state(fn () => ['target_server_id' => $server->id]);
        }

        return $this->state(fn () => ['target_server_id' => Server::factory()]);
    }
}
