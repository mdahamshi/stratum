<?php

namespace Database\Factories;

use App\Enums\ProxmoxGuestType;
use App\Models\HostFact;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HostFact>
 */
class HostFactFactory extends Factory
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
            'os' => 'Linux',
            'kernel' => fake()->randomElement(['5.15.0-119-generic', '6.8.12-4-pve']),
            'docker_version' => fake()->randomElement(['27.1.1', '26.1.4']),
            'disk_layout' => [
                ['name' => 'sda', 'size' => '512.1G', 'type' => 'disk', 'mountpoint' => null],
                ['name' => 'sda1', 'size' => '512G', 'type' => 'part', 'mountpoint' => '/'],
            ],
            'is_proxmox_guest' => false,
            'proxmox_guest_type' => null,
            'proxmox_storage_pools' => null,
            'probed_at' => now(),
        ];
    }

    /**
     * Indicate that the host is a Proxmox guest.
     */
    public function proxmoxGuest(ProxmoxGuestType $guestType): static
    {
        return $this->state(fn (array $attributes) => [
            'is_proxmox_guest' => true,
            'proxmox_guest_type' => $guestType,
            'kernel' => '6.8.12-4-pve',
        ]);
    }
}
