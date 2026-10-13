<?php

namespace App\Policies;

use App\Models\UserClassificationCorrection;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;

class UserClassificationCorrectionPolicy
{
    use OwnsViaServer;

    protected function ownerIdOf(Model $model): ?int
    {
        /** @var UserClassificationCorrection $model */
        return $model->user_id;
    }
}
