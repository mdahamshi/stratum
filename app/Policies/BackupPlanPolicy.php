<?php

namespace App\Policies;

use App\Models\BackupPlan;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class BackupPlanPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var BackupPlan $model */
        return $model->server;
    }
}
