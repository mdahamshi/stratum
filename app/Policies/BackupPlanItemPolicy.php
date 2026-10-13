<?php

namespace App\Policies;

use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class BackupPlanItemPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var BackupPlanItem $model */
        return $model->plan?->server;
    }
}
