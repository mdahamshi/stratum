<?php

namespace Database\Factories;

use App\Models\ComposeStack;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<ComposeStack>
 */
class ComposeStackFactory extends Factory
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
            'compose_project' => fake()->randomElement(['jellyfin', 'immich', 'postgres', 'plex', 'redis', 'nginx']),
            'compose_working_dir' => '',
            'name_override' => null,
            'excluded_at' => Carbon::now(),
        ];
    }
}
