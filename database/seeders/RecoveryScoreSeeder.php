<?php

namespace Database\Seeders;

use App\Models\RecoveryScore;
use Illuminate\Database\Seeder;

class RecoveryScoreSeeder extends Seeder
{
    public function run(): void
    {
        RecoveryScore::factory()->count(2)->create();
    }
}
