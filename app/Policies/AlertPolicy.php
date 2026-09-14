<?php

namespace App\Policies;

use App\Models\Alert;
use App\Models\User;

class AlertPolicy
{
    public function view(User $user, Alert $alert): bool
    {
        return $this->ownsServer($user, $alert);
    }

    public function update(User $user, Alert $alert): bool
    {
        return $this->ownsServer($user, $alert);
    }

    public function delete(User $user, Alert $alert): bool
    {
        return $this->ownsServer($user, $alert);
    }

    private function ownsServer(User $user, Alert $alert): bool
    {
        return $user->id === $alert->server?->user_id;
    }
}
