<?php

namespace App\Models;

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunApplicationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $verification_run_id
 * @property int|null $verification_run_stack_id
 * @property int|null $application_id
 * @property string $application_name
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
    'verification_run_stack_id',
    'application_id',
    'application_name',
    'status',
    'health_check',
    'rto_seconds',
    'error',
    'failure_class',
    'started_at',
    'completed_at',
])]
class VerificationRunApplication extends Model
{
    protected $table = 'verification_run_apps';

    /** @return BelongsTo<VerificationRun, $this> */
    public function verificationRun(): BelongsTo
    {
        return $this->belongsTo(VerificationRun::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** @return BelongsTo<VerificationRunStack, $this> */
    public function stack(): BelongsTo
    {
        return $this->belongsTo(VerificationRunStack::class, 'verification_run_stack_id');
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
