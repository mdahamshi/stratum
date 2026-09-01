<?php

namespace Database\Seeders;

use App\Models\Backup;
use Illuminate\Database\Seeder;

class BackupSeeder extends Seeder
{
    public function run(): void
    {
        Backup::factory()->count(2)->create();
    }
}
