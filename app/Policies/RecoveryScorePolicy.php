<?php

namespace App\Policies;

use App\Models\RecoveryScore;
use App\Models\User;

class RecoveryScorePolicy
{
    public function view(User $user, RecoveryScore $recoveryScore): bool
    {
        return $this->ownsServer($user, $recoveryScore);
    }

    public function update(User $user, RecoveryScore $recoveryScore): bool
    {
        return $this->ownsServer($user, $recoveryScore);
    }

    public function delete(User $user, RecoveryScore $recoveryScore): bool
    {
        return $this->ownsServer($user, $recoveryScore);
    }

    private function ownsServer(User $user, RecoveryScore $recoveryScore): bool
    {
        return $user->id === $recoveryScore->server?->user_id;
    }
}
