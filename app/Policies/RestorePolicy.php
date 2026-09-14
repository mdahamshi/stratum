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
        if ($user->id !== $restore->server?->user_id) {
            return false;
        }

        if ($restore->target_server_id !== null) {
            return $user->id === $restore->targetServer?->user_id;
        }

        return true;
    }
}
