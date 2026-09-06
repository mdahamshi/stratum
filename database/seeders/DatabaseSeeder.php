<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $this->call([
            UserSshKeySeeder::class,
            ServerSeeder::class,
            HostFactSeeder::class,
            ApplicationSeeder::class,
            StorageItemSeeder::class,
            ClassificationRuleSeeder::class,
            ClassificationSeeder::class,
            BackupPlanSeeder::class,
            BackupPlanItemSeeder::class,
            BackupDestinationSeeder::class,
            BackupSeeder::class,
            RestoreSeeder::class,
            VerificationRunSeeder::class,
            RecoveryScoreSeeder::class,
            DiskLayoutAdvisorySeeder::class,
            UserClassificationCorrectionSeeder::class,
        ]);
    }
}
