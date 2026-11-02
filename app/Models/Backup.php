<?php

namespace App\Models;

use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use Database\Factories\BackupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property int|null $plan_id
 * @property int $repository_id
 * @property BackupStatus $status
 * @property string|null $snapshot_id
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $pruned_at
 * @property array<string, mixed>|null $manifest
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'plan_id',
    'repository_id',
    'status',
    'phase',
    'progress_percent',
    'progress_bytes_done',
    'progress_total_bytes',
    'progress_files_done',
    'progress_total_files',
    'snapshot_id',
    'started_at',
    'completed_at',
    'pruned_at',
    'manifest',
    'trigger',
    'triggered_by',
])]
class Backup extends Model
{
    public const IN_FLIGHT_STATUSES = [BackupStatus::QUEUED, BackupStatus::RUNNING];

    /** @use HasFactory<BackupFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<BackupPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(BackupPlan::class, 'plan_id');
    }

    /** @return BelongsTo<BackupRepository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(BackupRepository::class, 'repository_id');
    }

    /** @return BelongsTo<User, $this> */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /** @return HasMany<Restore, $this> */
    public function restores(): HasMany
    {
        return $this->hasMany(Restore::class);
    }

    public function isInFlight(): bool
    {
        return in_array($this->status, self::IN_FLIGHT_STATUSES, true);
    }

    /**
     * @param  Builder<Backup>  $query
     */
    public function scopeInFlight(Builder $query): void
    {
        $query->whereIn('status', self::IN_FLIGHT_STATUSES);
    }

    /**
     * Scope a query to only include backups that are restorable.
     *
     * A backup is restorable when:
     * - Its repository is not purged (purged_at is null), OR
     * - Its completed_at is after the repository's purged_at
     *
     * Backups completed at or before the purge are excluded.
     *
     * Pruned backups (pruned_at is not null) are excluded: their snapshot has
     * been removed by retention cleanup and can no longer be restored.
     *
     * @param  Builder<Backup>  $query
     * @return Builder<Backup>
     */
    public function scopeRestorable(Builder $query): Builder
    {
        return $query->whereNull('pruned_at')->where(function (Builder $q) {
            $q->whereHas('repository', fn (Builder $q) => $q->whereNull('purged_at'))
                ->orWhereHas('repository', fn (Builder $q) => $q->whereNotNull('purged_at')
                    ->whereColumn('backups.completed_at', '>', 'backup_repositories.purged_at'));
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BackupStatus::class,
            'trigger' => BackupTrigger::class,
            'phase' => BackupPhase::class,
            'progress_percent' => 'float',
            'progress_bytes_done' => 'integer',
            'progress_total_bytes' => 'integer',
            'progress_files_done' => 'integer',
            'progress_total_files' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'pruned_at' => 'datetime',
            'manifest' => 'array',
        ];
    }
}
