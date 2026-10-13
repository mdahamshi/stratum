<?php

namespace App\Policies;

use App\Models\User;
use App\Models\UserSshKey;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class UserSshKeyPolicy
{
    use OwnsViaServer;

    public function create(User $user): bool
    {
        return true;
    }

    protected function ownerIdOf(Model $model): ?int
    {
        /** @var UserSshKey $model */
        return $model->user_id;
    }
}
