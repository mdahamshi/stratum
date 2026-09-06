<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\UserSshKey;
use Illuminate\Database\Seeder;

class UserSshKeySeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->count() === 0) {
            return;
        }

        User::query()->each(function (User $user): void {
            UserSshKey::factory()->count(1)->create([
                'user_id' => $user->id,
                'label' => 'default',
            ]);
        });
    }
}
