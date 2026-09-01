<?php

namespace Database\Seeders;

use App\Models\Restore;
use Illuminate\Database\Seeder;

class RestoreSeeder extends Seeder
{
    public function run(): void
    {
        Restore::factory()->count(2)->create();
    }
}
