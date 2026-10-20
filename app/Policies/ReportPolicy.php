<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\Server;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class ReportPolicy
{
    use OwnsViaServer;

    protected function serverOf(Model $model): ?Server
    {
        /** @var Report $model */
        return $model->server;
    }
}
