<?php

namespace Database\Seeders;

use App\Models\Application;
use App\Models\StorageItem;
use Illuminate\Database\Seeder;

class StorageItemSeeder extends Seeder
{
    public function run(): void
    {
        StorageItem::factory()->count(3)->create();

        $jellyfin = Application::factory()->create(['slug' => 'jellyfin', 'name' => 'Jellyfin']);
        $postgres = Application::factory()->create(['slug' => 'postgres', 'name' => 'Postgres']);

        StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')->asDockerVolume()->create();
        StorageItem::factory()->forApplication($postgres, 'postgres_data', '/var/lib/postgresql/data')->asDockerVolume()->create();
    }
}
