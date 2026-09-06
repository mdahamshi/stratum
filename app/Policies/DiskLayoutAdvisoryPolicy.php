<?php

namespace App\Policies;

use App\Models\DiskLayoutAdvisory;
use App\Models\User;

class DiskLayoutAdvisoryPolicy
{
    public function view(User $user, DiskLayoutAdvisory $advisory): bool
    {
        return $this->ownsServer($user, $advisory);
    }

    public function update(User $user, DiskLayoutAdvisory $advisory): bool
    {
        return $this->ownsServer($user, $advisory);
    }

    public function delete(User $user, DiskLayoutAdvisory $advisory): bool
    {
        return $this->ownsServer($user, $advisory);
    }

    private function ownsServer(User $user, DiskLayoutAdvisory $advisory): bool
    {
        return $user->id === $advisory->storageItem?->server?->user_id;
    }
}
