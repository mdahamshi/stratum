<?php

namespace Database\Factories;

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BackupRepository>
 */
class BackupRepositoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $user = User::factory()->create();

        return [
            'backup_destination_id' => BackupDestination::factory()->create(['user_id' => $user->id])->id,
            'server_id' => Server::factory()->create(['user_id' => $user->id])->id,
            'path' => 'server-'.fake()->unique()->numberBetween(1, 99999),
            'repository_password' => Str::random(48),
            'keep_daily' => 7,
            'keep_weekly' => 4,
            'keep_monthly' => 12,
            'initialized_at' => null,
            'last_checked_at' => null,
            'last_check_status' => null,
        ];
    }
}
