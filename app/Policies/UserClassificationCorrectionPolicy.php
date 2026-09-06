<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserClassificationCorrection;

class UserClassificationCorrectionPolicy
{
    public function view(User $user, UserClassificationCorrection $correction): bool
    {
        return $this->owns($user, $correction);
    }

    public function update(User $user, UserClassificationCorrection $correction): bool
    {
        return $this->owns($user, $correction);
    }

    public function delete(User $user, UserClassificationCorrection $correction): bool
    {
        return $this->owns($user, $correction);
    }

    private function owns(User $user, UserClassificationCorrection $correction): bool
    {
        return $user->id === $correction->user_id;
    }
}
