<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Application>
 */
class ApplicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = fake()->randomElement(['jellyfin', 'immich', 'postgres', 'plex']);

        return [
            'server_id' => Server::factory(),
            'slug' => $slug,
            'name' => ucfirst($slug),
            'container_name' => str_replace('_', '-', $slug).'-web',
            'image' => 'lscr.io/linuxserver/'.$slug.':latest',
            'runtime_env' => ['APP_ENV=production', 'DB_HOST=postgres'],
            'metadata' => [
                'labels' => ['backup' => 'daily'],
            ],
        ];
    }
}
