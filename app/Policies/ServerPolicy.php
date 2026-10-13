<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\User;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class ServerPolicy
{
    use OwnsViaServer;

    public function create(User $user): bool
    {
        return true;
    }

    protected function ownerIdOf(Model $model): ?int
    {
        /** @var Server $model */
        return $model->user_id;
    }
}
