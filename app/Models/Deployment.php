<?php

namespace App\Models;

use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $restore_id
 * @property string $project
 * @property DeploymentStatus $status
 * @property DeploymentPhase|null $phase
 * @property string|null $deploy_path
 * @property string|null $error
 * @property string|null $log_tail
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'restore_id',
    'project',
    'status',
    'phase',
    'deploy_path',
    'binds_restore_tree',
    'error',
    'log_tail',
    'started_at',
    'completed_at',
])]
class Deployment extends Model
{
    /** @use HasFactory<DeploymentFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeploymentStatus::class,
            'phase' => DeploymentPhase::class,
            'binds_restore_tree' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Restore, $this> */
    public function restore(): BelongsTo
    {
        return $this->belongsTo(Restore::class);
    }
}
