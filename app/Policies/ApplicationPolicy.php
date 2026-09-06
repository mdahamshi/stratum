<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\User;

class ApplicationPolicy
{
    public function view(User $user, Application $application): bool
    {
        return $this->ownsServer($user, $application);
    }

    public function update(User $user, Application $application): bool
    {
        return $this->ownsServer($user, $application);
    }

    public function delete(User $user, Application $application): bool
    {
        return $this->ownsServer($user, $application);
    }

    private function ownsServer(User $user, Application $application): bool
    {
        return $user->id === $application->server?->user_id;
    }
}
