<?php

namespace App\Policies;

use App\Models\BackupPlan;
use App\Models\User;

class BackupPlanPolicy
{
    public function view(User $user, BackupPlan $backupPlan): bool
    {
        return $this->ownsServer($user, $backupPlan);
    }

    public function update(User $user, BackupPlan $backupPlan): bool
    {
        return $this->ownsServer($user, $backupPlan);
    }

    public function delete(User $user, BackupPlan $backupPlan): bool
    {
        return $this->ownsServer($user, $backupPlan);
    }

    private function ownsServer(User $user, BackupPlan $backupPlan): bool
    {
        return $user->id === $backupPlan->server?->user_id;
    }
}
