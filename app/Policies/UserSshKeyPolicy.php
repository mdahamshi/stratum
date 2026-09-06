<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserSshKey;

class UserSshKeyPolicy
{
    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, UserSshKey $key): bool
    {
        return $this->owns($user, $key);
    }

    public function update(User $user, UserSshKey $key): bool
    {
        return $this->owns($user, $key);
    }

    public function delete(User $user, UserSshKey $key): bool
    {
        return $this->owns($user, $key);
    }

    private function owns(User $user, UserSshKey $key): bool
    {
        return $user->id === $key->user_id;
    }
}
