<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VerificationRun;

class VerificationRunPolicy
{
    public function view(User $user, VerificationRun $verificationRun): bool
    {
        return $this->ownsServer($user, $verificationRun);
    }

    public function update(User $user, VerificationRun $verificationRun): bool
    {
        return $this->ownsServer($user, $verificationRun);
    }

    public function delete(User $user, VerificationRun $verificationRun): bool
    {
        return $this->ownsServer($user, $verificationRun);
    }

    private function ownsServer(User $user, VerificationRun $verificationRun): bool
    {
        return $user->id === $verificationRun->server?->user_id;
    }
}
