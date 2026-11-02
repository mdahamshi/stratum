<?php

namespace App\Policies;

use App\Models\BackupRepository;
use App\Models\User;

class BackupRepositoryPolicy
{
    public function view(User $user, BackupRepository $backupRepository): bool
    {
        return $backupRepository->isOwnedBy($user);
    }

    public function update(User $user, BackupRepository $backupRepository): bool
    {
        return $backupRepository->isOwnedBy($user);
    }

    public function delete(User $user, BackupRepository $backupRepository): bool
    {
        return $backupRepository->isOwnedBy($user);
    }
}
