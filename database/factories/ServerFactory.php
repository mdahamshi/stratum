<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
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
            'name' => fake()->unique()->company(),
            'hostname' => fake()->unique()->ipv4(),
            'ssh_port' => 22,
            'ssh_user' => 'stratum',
            'ssh_key' => null,
        ];
    }

    /**
     * Indicate that the server is a Proxmox guest.
     */
    public function proxmoxGuest(string $guestType): static
    {
        return $this->afterCreating(function (Server $server) use ($guestType) {
            $server->hostFacts()->create([
                'is_proxmox_guest' => true,
                'proxmox_guest_type' => $guestType,
                'os' => 'Linux',
                'kernel' => '6.8.12-4-pve',
                'docker_version' => '27.1.1',
            ]);
        });
    }
}
