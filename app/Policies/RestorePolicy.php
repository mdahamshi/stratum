<?php

namespace App\Policies;

use App\Models\Restore;
use App\Models\User;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class RestorePolicy
{
    use OwnsViaServer;

    protected function owns(User $user, Model $model): bool
    {
        /** @var Restore $model */
        if ($user->id !== $model->server?->user_id) {
            return false;
        }

        if ($model->target_server_id !== null) {
            return $user->id === $model->targetServer?->user_id;
        }

        return true;
    }
}
