<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshKeyGenerator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserSshKey>
 */
class UserSshKeyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Uses the real SshKeyGenerator so every factory row carries a valid,
     * loadable keypair (fingerprint matches the public key), matching the
     * "don't mock with made-up output" fixture convention in AGENTS.md.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $generated = app(SshKeyGenerator::class)->generate();

        return [
            'user_id' => User::factory(),
            'label' => fake()->word(),
            'public_key' => $generated['public_key'],
            'private_key' => $generated['private_key'],
            'key_fingerprint' => $generated['key_fingerprint'],
            'is_active' => true,
        ];
    }
}
