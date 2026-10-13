<?php

namespace App\Policies;

use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class DiskLayoutAdvisoryPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var DiskLayoutAdvisory $model */
        return $model->storageItem?->server;
    }
}
