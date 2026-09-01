<?php

namespace Database\Seeders;

use App\Models\BackupDestination;
use Illuminate\Database\Seeder;

class BackupDestinationSeeder extends Seeder
{
    public function run(): void
    {
        BackupDestination::factory()->count(2)->create();
    }
}
