<?php

namespace Database\Factories;

use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use App\Models\DiskLayoutAdvisory;
use App\Models\StorageItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiskLayoutAdvisory>
 */
class DiskLayoutAdvisoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'storage_item_id' => StorageItem::factory(),
            'proxmox_guest_type' => ProxmoxGuestType::VM,
            'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
            'script_path' => null,
            'script_content' => "#!/usr/bin/env bash\n# Move cache off the vzdump-included disk (review before running)\n",
            'generated_at' => now(),
            'confirmed_run_at' => null,
            'last_restore_safety_result_id' => null,
        ];
    }

    /**
     * Build an advisory whose generated script the user confirmed running.
     */
    public function confirmedRun(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
            'script_path' => '/var/lib/stratum/scripts/scsi1-migrate-cache.sh',
            'confirmed_run_at' => now()->subWeek(),
        ]);
    }
}
