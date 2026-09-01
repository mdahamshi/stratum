<?php

namespace Database\Seeders;

use App\Models\UserClassificationCorrection;
use Illuminate\Database\Seeder;

class UserClassificationCorrectionSeeder extends Seeder
{
    public function run(): void
    {
        UserClassificationCorrection::factory()->count(2)->create();
    }
}
