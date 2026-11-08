<?php

namespace App\Models;

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunApplicationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $verification_run_id
 * @property string $stack_key
 * @property string $display_name
 * @property VerificationRunApplicationStatus $status
 * @property string|null $health_check
 * @property int|null $rto_seconds
 * @property string|null $error
 * @property RestoreTestFailureClass|null $failure_class
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'verification_run_id',
    'stack_key',
    'display_name',
    'status',
    'health_check',
    'rto_seconds',
    'error',
    'failure_class',
    'started_at',
    'completed_at',
])]
class VerificationRunStack extends Model
{
    /** @return BelongsTo<VerificationRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(VerificationRun::class, 'verification_run_id');
    }

    /** @return HasMany<VerificationRunApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(VerificationRunApplication::class, 'verification_run_stack_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VerificationRunApplicationStatus::class,
            'failure_class' => RestoreTestFailureClass::class,
            'rto_seconds' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
