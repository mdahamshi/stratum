<?php

namespace Database\Seeders;

use App\Models\DiskLayoutAdvisory;
use Illuminate\Database\Seeder;

class DiskLayoutAdvisorySeeder extends Seeder
{
    public function run(): void
    {
        DiskLayoutAdvisory::factory()->create();
        DiskLayoutAdvisory::factory()->confirmedRun()->create();
    }
}
