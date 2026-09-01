<?php

namespace Database\Factories;

use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecoveryScore>
 */
class RecoveryScoreFactory extends Factory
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
            'verification_run_id' => VerificationRun::factory(),
            'backup_completed_score' => 20,
            'db_dump_integrity_score' => 20,
            'persistent_volumes_score' => 20,
            'derived_excluded_score' => 10,
            'restore_safety_score' => 0,
            'verified_restore_score' => 20,
            'staleness_capped' => false,
            'unknown_data_penalty' => 0,
            'total' => 90,
            'calculated_at' => now(),
        ];
    }
}
