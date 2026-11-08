<?php

namespace App\Models;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use Database\Factories\VerificationRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property VerificationRunKind $kind
 * @property VerificationRunStatus $status
 * @property int|null $rto_seconds
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property array<string, mixed>|null $results
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'kind',
    'status',
    'rto_seconds',
    'started_at',
    'completed_at',
    'results',
])]
class VerificationRun extends Model
{
    /** @use HasFactory<VerificationRunFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return HasMany<RecoveryScore, $this> */
    public function recoveryScores(): HasMany
    {
        return $this->hasMany(RecoveryScore::class);
    }

    /** @return HasMany<VerificationRunApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(VerificationRunApplication::class);
    }

    /** @return HasMany<VerificationRunStack, $this> */
    public function stacks(): HasMany
    {
        return $this->hasMany(VerificationRunStack::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => VerificationRunKind::class,
            'status' => VerificationRunStatus::class,
            'rto_seconds' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'results' => 'array',
        ];
    }
}
