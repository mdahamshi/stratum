<?php

namespace App\Policies;

use App\Models\Restore;
use App\Models\User;

class RestorePolicy
{
    public function view(User $user, Restore $restore): bool
    {
        return $this->ownsServer($user, $restore);
    }

    public function update(User $user, Restore $restore): bool
    {
        return $this->ownsServer($user, $restore);
    }

    public function delete(User $user, Restore $restore): bool
    {
        return $this->ownsServer($user, $restore);
    }

    private function ownsServer(User $user, Restore $restore): bool
    {
        return $user->id === $restore->server?->user_id;
    }
}
