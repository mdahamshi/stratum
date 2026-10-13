<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\VerificationRun;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class VerificationRunPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var VerificationRun $model */
        return $model->server;
    }
}
