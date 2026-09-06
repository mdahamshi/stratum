<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\User;

class ServerPolicy
{
    /**
     * Determine whether the user can view the server.
     */
    public function view(User $user, Server $server): bool
    {
        return $this->owns($user, $server);
    }

    /**
     * Determine whether the user can create servers.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the server.
     */
    public function update(User $user, Server $server): bool
    {
        return $this->owns($user, $server);
    }

    /**
     * Determine whether the user can delete the server.
     */
    public function delete(User $user, Server $server): bool
    {
        return $this->owns($user, $server);
    }

    private function owns(User $user, Server $server): bool
    {
        return $user->id === $server->user_id;
    }
}
