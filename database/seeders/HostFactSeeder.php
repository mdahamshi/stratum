<?php

namespace Database\Seeders;

use App\Enums\ProxmoxGuestType;
use App\Models\HostFact;
use Illuminate\Database\Seeder;

class HostFactSeeder extends Seeder
{
    public function run(): void
    {
        HostFact::factory()->count(2)->create();

        HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create();
    }
}
