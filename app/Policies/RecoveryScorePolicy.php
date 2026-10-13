<?php

namespace App\Policies;

use App\Models\RecoveryScore;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class RecoveryScorePolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var RecoveryScore $model */
        return $model->server;
    }
}
