<?php

namespace Database\Factories;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Backup>
 */
class BackupFactory extends Factory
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
            'plan_id' => function (array $attributes): int {
                $serverId = $attributes['server_id'];

                return BackupPlan::factory()->create(['server_id' => $serverId])->id;
            },
            'repository_id' => function (array $attributes): int {
                $serverId = $attributes['server_id'];
                $userId = Server::query()->whereKey($serverId)->value('user_id');

                $destination = BackupDestination::factory()->create([
                    'user_id' => $userId,
                ]);

                $repository = BackupRepository::create([
                    'backup_destination_id' => $destination->id,
                    'server_id' => $serverId,
                    'path' => 'server-'.$serverId,
                    'repository_password' => Str::random(48),
                    'keep_daily' => 7,
                    'keep_weekly' => 4,
                    'keep_monthly' => 12,
                ]);

                return $repository->id;
            },
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => (string) Str::uuid(),
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'manifest' => [
                'included' => 2,
                'excluded' => 1,
            ],
        ];
    }
}
