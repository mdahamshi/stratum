<?php

namespace App\Policies;

use App\Models\Backup;
use App\Models\User;

class BackupPolicy
{
    public function view(User $user, Backup $backup): bool
    {
        return $this->ownsServer($user, $backup);
    }

    public function update(User $user, Backup $backup): bool
    {
        return $this->ownsServer($user, $backup);
    }

    public function delete(User $user, Backup $backup): bool
    {
        return $this->ownsServer($user, $backup);
    }

    private function ownsServer(User $user, Backup $backup): bool
    {
        return $user->id === $backup->server?->user_id;
    }
}
