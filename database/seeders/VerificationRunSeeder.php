<?php

namespace Database\Seeders;

use App\Models\VerificationRun;
use Illuminate\Database\Seeder;

class VerificationRunSeeder extends Seeder
{
    public function run(): void
    {
        VerificationRun::factory()->create();
        VerificationRun::factory()->failed()->create();
    }
}
