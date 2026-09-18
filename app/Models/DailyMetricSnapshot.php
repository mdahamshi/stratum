<?php

namespace App\Models;

use Database\Factories\DailyMetricSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property Carbon $recorded_at
 * @property int $classified_items
 * @property int $unknown_items
 * @property int|null $unknown_bytes
 * @property int|null $included_bytes
 * @property int|null $excluded_bytes
 * @property int $restores_total
 * @property int $restores_failed
 * @property int $verification_runs_total
 * @property int $verification_runs_failed
 * @property int|null $avg_rto_seconds
 * @property int|null $first_backup_seconds
 * @property-read Server $server
 */
#[Fillable(['server_id', 'recorded_at', 'classified_items', 'unknown_items', 'unknown_bytes', 'included_bytes', 'excluded_bytes', 'restores_total', 'restores_failed', 'verification_runs_total', 'verification_runs_failed', 'avg_rto_seconds', 'first_backup_seconds'])]
class DailyMetricSnapshot extends Model
{
    /** @use HasFactory<DailyMetricSnapshotFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'classified_items' => 'integer',
            'unknown_items' => 'integer',
            'unknown_bytes' => 'integer',
            'included_bytes' => 'integer',
            'excluded_bytes' => 'integer',
            'restores_total' => 'integer',
            'restores_failed' => 'integer',
            'verification_runs_total' => 'integer',
            'verification_runs_failed' => 'integer',
            'avg_rto_seconds' => 'integer',
            'first_backup_seconds' => 'integer',
        ];
    }
}
