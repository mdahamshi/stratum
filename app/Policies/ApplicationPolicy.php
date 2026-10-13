<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class ApplicationPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var Application $model */
        return $model->server;
    }
}
