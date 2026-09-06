<?php

namespace App\Policies;

use App\Models\Classification;
use App\Models\User;

class ClassificationPolicy
{
    public function view(User $user, Classification $classification): bool
    {
        return $this->ownsServer($user, $classification);
    }

    public function update(User $user, Classification $classification): bool
    {
        return $this->ownsServer($user, $classification);
    }

    public function delete(User $user, Classification $classification): bool
    {
        return $this->ownsServer($user, $classification);
    }

    private function ownsServer(User $user, Classification $classification): bool
    {
        return $user->id === $classification->storageItem?->server?->user_id;
    }
}
