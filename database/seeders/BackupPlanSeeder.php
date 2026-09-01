<?php

namespace Database\Seeders;

use App\Models\BackupPlan;
use Illuminate\Database\Seeder;

class BackupPlanSeeder extends Seeder
{
    public function run(): void
    {
        $first = BackupPlan::factory()->create();
        BackupPlan::factory()->after($first)->create();
    }
}
