<?php

namespace App\Models;

use Database\Factories\BackupPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property int $server_id
 * @property int|null $previous_plan_id
 * @property string|null $name
 * @property int|null $total_size_bytes
 * @property int|null $required_size_bytes
 * @property int|null $excluded_size_bytes
 * @property int|null $review_size_bytes
 * @property int|null $unknown_size_bytes
 * @property Carbon|null $generated_at
 * @property Carbon|null $finalized_at
 * @property string|null $blocked_reason
 * @property bool $schedule_enabled
 * @property string $schedule_cron
 * @property string|null $schedule_timezone
 * @property bool $verification_enabled
 * @property int|null $verification_integrity_interval_minutes
 * @property int|null $verification_restore_interval_minutes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'previous_plan_id',
    'name',
    'total_size_bytes',
    'required_size_bytes',
    'excluded_size_bytes',
    'review_size_bytes',
    'unknown_size_bytes',
    'generated_at',
    'finalized_at',
    'blocked_reason',
    'schedule_enabled',
    'schedule_cron',
    'schedule_timezone',
    'verification_enabled',
    'verification_integrity_interval_minutes',
    'verification_restore_interval_minutes',
])]
class BackupPlan extends Model
{
    /** @use HasFactory<BackupPlanFactory> */
    use HasFactory;

    /**
     * The newest finalized, unblocked plan for a server.
     *
     * "Newest" is `finalized_at desc` with `id desc` as tie-break — the single
     * ordering contract every latest-plan consumer shares. The ordering is
     * spelled out rather than left to `latest('finalized_at')` because Postgres
     * orders NULLs FIRST on a plain DESC; the tie-break keeps a same-second
     * rebuild deterministic.
     */
    public static function latestFinalizedFor(Server $server): ?self
    {
        return static::query()
            ->where('server_id', $server->id)
            ->whereNotNull('finalized_at')
            ->whereNull('blocked_reason')
            ->orderByRaw('finalized_at desc nulls last, id desc')
            ->first();
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<BackupPlan, $this> */
    public function previousPlan(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_plan_id');
    }

    /** @return HasMany<BackupPlanItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BackupPlanItem::class, 'plan_id');
    }

    /**
     * The auto-exclude entries collected from included plan items.
     *
     * Flattens each included item's `excludes` array, de-duplicating by
     * `path` (first occurrence wins) and re-indexing the result.
     *
     * @return Collection<int, mixed>
     */
    public function autoExcludes(): Collection
    {
        return $this->items()
            ->where('included', true)
            ->get()
            ->flatMap(fn ($item) => $item->excludes ?? [])
            ->unique('path')
            ->values();
    }

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class, 'plan_id');
    }

    /** @return HasOne<Backup, $this> */
    public function backup(): HasOne
    {
        return $this->hasOne(Backup::class, 'plan_id')->latest('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_size_bytes' => 'integer',
            'required_size_bytes' => 'integer',
            'excluded_size_bytes' => 'integer',
            'review_size_bytes' => 'integer',
            'unknown_size_bytes' => 'integer',
            'generated_at' => 'datetime',
            'finalized_at' => 'datetime',
            'blocked_reason' => 'string',
            'schedule_enabled' => 'boolean',
            'schedule_cron' => 'string',
            'schedule_timezone' => 'string',
            'verification_enabled' => 'boolean',
            'verification_integrity_interval_minutes' => 'integer',
            'verification_restore_interval_minutes' => 'integer',
        ];
    }
}
