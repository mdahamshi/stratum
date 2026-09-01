<?php

namespace App\Models;

use Database\Factories\RecoveryScoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property int|null $verification_run_id
 * @property int|null $backup_completed_score
 * @property int|null $db_dump_integrity_score
 * @property int|null $persistent_volumes_score
 * @property int|null $derived_excluded_score
 * @property int|null $restore_safety_score
 * @property int|null $verified_restore_score
 * @property bool $staleness_capped
 * @property int $unknown_data_penalty
 * @property int $total
 * @property Carbon|null $calculated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'verification_run_id',
    'backup_completed_score',
    'db_dump_integrity_score',
    'persistent_volumes_score',
    'derived_excluded_score',
    'restore_safety_score',
    'verified_restore_score',
    'staleness_capped',
    'unknown_data_penalty',
    'total',
    'calculated_at',
])]
class RecoveryScore extends Model
{
    /** @use HasFactory<RecoveryScoreFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<VerificationRun, $this> */
    public function verificationRun(): BelongsTo
    {
        return $this->belongsTo(VerificationRun::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'backup_completed_score' => 'integer',
            'db_dump_integrity_score' => 'integer',
            'persistent_volumes_score' => 'integer',
            'derived_excluded_score' => 'integer',
            'restore_safety_score' => 'integer',
            'verified_restore_score' => 'integer',
            'staleness_capped' => 'boolean',
            'unknown_data_penalty' => 'integer',
            'total' => 'integer',
            'calculated_at' => 'datetime',
        ];
    }
}
