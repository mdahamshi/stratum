<?php

namespace App\Policies;

use App\Models\BackupPlanItem;
use App\Models\User;

class BackupPlanItemPolicy
{
    public function view(User $user, BackupPlanItem $backupPlanItem): bool
    {
        return $this->ownsServer($user, $backupPlanItem);
    }

    public function update(User $user, BackupPlanItem $backupPlanItem): bool
    {
        return $this->ownsServer($user, $backupPlanItem);
    }

    public function delete(User $user, BackupPlanItem $backupPlanItem): bool
    {
        return $this->ownsServer($user, $backupPlanItem);
    }

    private function ownsServer(User $user, BackupPlanItem $backupPlanItem): bool
    {
        return $user->id === $backupPlanItem->plan?->server?->user_id;
    }
}
