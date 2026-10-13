<?php

namespace App\Policies;

use App\Models\Classification;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class ClassificationPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var Classification $model */
        return $model->storageItem?->server;
    }
}
