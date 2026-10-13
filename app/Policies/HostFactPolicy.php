<?php

namespace App\Policies;

use App\Models\HostFact;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class HostFactPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var HostFact $model */
        return $model->server;
    }
}
