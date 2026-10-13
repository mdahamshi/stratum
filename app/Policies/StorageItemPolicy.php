<?php

namespace App\Policies;

use App\Models\Server;
use App\Models\StorageItem;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class StorageItemPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var StorageItem $model */
        return $model->server;
    }
}
