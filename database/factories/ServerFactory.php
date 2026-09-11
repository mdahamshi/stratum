<?php

namespace Database\Factories;

use App\Enums\ServerConnectionStatus;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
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
            'preferred_backup_destination_id' => null,
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ];
    }

    /**
     * Every server references a real UserSshKey owned by the same user that
     * owns the server, rather than a raw private-key string. This makes all
     * tests that build a Server through this factory get a loadable keypair
     * without a live SSH connection.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Server $server): void {
            if ($server->ssh_key_id === null) {
                $server->ssh_key_id = UserSshKey::factory()->create([
                    'user_id' => $server->user_id,
                ])->getKey();

                $server->save();
            }
        });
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
