<?php

namespace Database\Seeders;

use App\Models\BackupPlanItem;
use Illuminate\Database\Seeder;

class BackupPlanItemSeeder extends Seeder
{
    public function run(): void
    {
        BackupPlanItem::factory()->count(2)->create();
        BackupPlanItem::factory()->excluded()->create();
    }
}
