<?php

namespace Database\Seeders;

use App\Models\Classification;
use Illuminate\Database\Seeder;

class ClassificationSeeder extends Seeder
{
    public function run(): void
    {
        Classification::factory()->count(2)->create();
        Classification::factory()->derived()->create();
        Classification::factory()->likely()->create();
        Classification::factory()->unresolved()->create();
    }
}
