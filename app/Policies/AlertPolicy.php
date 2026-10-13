<?php

namespace App\Policies;

use App\Models\Alert;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class AlertPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var Alert $model */
        return $model->server;
    }
}
