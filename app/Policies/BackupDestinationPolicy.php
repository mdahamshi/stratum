<?php

namespace App\Policies;

use App\Models\BackupDestination;
use App\Models\User;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class BackupDestinationPolicy
{
    use OwnsViaServer;

    public function create(User $user): bool
    {
        return true;
    }

    protected function ownerIdOf(Model $model): ?int
    {
        /** @var BackupDestination $model */
        return $model->user_id;
    }
}
