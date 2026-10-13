<?php

namespace App\Policies\Concerns;

use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Supplies the view/update/delete ownership triad for policies whose model is
 * owned either directly (via its own `user_id`) or transitively through its
 * owning Server. Override serverOf() for server-owned models, or ownerIdOf()
 * for directly-owned ones.
 */
trait OwnsViaServer
{
    public function view(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    public function update(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->owns($user, $model);
    }

    protected function owns(User $user, Model $model): bool
    {
        return $user->id === $this->ownerIdOf($model);
    }

    protected function ownerIdOf(Model $model): ?int
    {
        return $this->serverOf($model)?->user_id;
    }

    protected function serverOf(Model $model): ?Server
    {
        return null;
    }
}
