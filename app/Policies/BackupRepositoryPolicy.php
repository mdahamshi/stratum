<?php

namespace App\Policies;

use App\Models\BackupRepository;
use App\Models\User;

class BackupRepositoryPolicy
{
    public function view(User $user, BackupRepository $backupRepository): bool
    {
        return $user->id === $backupRepository->server?->user_id;
    }

    public function update(User $user, BackupRepository $backupRepository): bool
    {
        return $user->id === $backupRepository->server?->user_id;
    }

    public function delete(User $user, BackupRepository $backupRepository): bool
    {
        return $user->id === $backupRepository->server?->user_id;
    }
}
