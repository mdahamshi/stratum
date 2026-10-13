<?php

namespace App\Policies;

use App\Models\Backup;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class BackupPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var Backup $model */
        return $model->server;
    }
}
