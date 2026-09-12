<?php

namespace Database\Factories;

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserClassificationCorrection>
 */
class UserClassificationCorrectionFactory extends Factory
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
            'path_signature' => 'jellyfin:/cache/transcodes',
            'data_nature' => DataNature::DERIVED,
            'original_tier' => Tier::UNKNOWN,
            'source_classification_resolution_id' => Classification::factory(),
            'size_bytes' => fake()->numberBetween(1024, 1073741824),
            'mount_type' => fake()->randomElement([MountType::BIND, MountType::VOLUME, MountType::TMPFS]),
            'host_os' => fake()->word(),
            'host_application' => fake()->word(),
        ];
    }
}
