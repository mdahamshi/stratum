<?php

namespace App\Policies;

use App\Models\BackupDestination;
use App\Models\User;

class BackupDestinationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, BackupDestination $backupDestination): bool
    {
        return $user->id === $backupDestination->user_id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, BackupDestination $backupDestination): bool
    {
        return $user->id === $backupDestination->user_id;
    }

    public function delete(User $user, BackupDestination $backupDestination): bool
    {
        return $user->id === $backupDestination->user_id;
    }
}
