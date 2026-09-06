<?php

namespace App\Policies;

use App\Models\HostFact;
use App\Models\User;

class HostFactPolicy
{
    public function view(User $user, HostFact $hostFact): bool
    {
        return $this->ownsServer($user, $hostFact);
    }

    public function update(User $user, HostFact $hostFact): bool
    {
        return $this->ownsServer($user, $hostFact);
    }

    public function delete(User $user, HostFact $hostFact): bool
    {
        return $this->ownsServer($user, $hostFact);
    }

    private function ownsServer(User $user, HostFact $hostFact): bool
    {
        return $user->id === $hostFact->server?->user_id;
    }
}
