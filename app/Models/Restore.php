<?php

namespace App\Models;

use App\Enums\RestoreStatus;
use Database\Factories\RestoreFactory;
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
 * @property int $backup_id
 * @property int|null $target_server_id
 * @property RestoreStatus $status
 * @property bool $restore_databases
 * @property bool $restore_persistent
 * @property bool $deploy_after_restore
 * @property string|null $target_path
 * @property string|null $error
 * @property list<string>|null $include_paths
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'backup_id',
    'target_server_id',
    'status',
    'restore_databases',
    'restore_persistent',
    'deploy_after_restore',
    'progress_percent',
    'progress_bytes_done',
    'progress_total_bytes',
    'progress_files_done',
    'progress_total_files',
    'target_path',
    'error',
    'include_paths',
    'started_at',
    'completed_at',
])]
class Restore extends Model
{
    public const IN_FLIGHT_STATUSES = [RestoreStatus::QUEUED, RestoreStatus::RUNNING];

    /** @use HasFactory<RestoreFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Backup, $this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function targetServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'target_server_id');
    }

    /**
     * @param  Builder<Restore>  $query
     */
    public function scopeInFlight(Builder $query): void
    {
        $query->whereIn('status', self::IN_FLIGHT_STATUSES);
    }

    /**
     * Scope to find restores executing on a given server.
     * Matches rows where target_server_id = server id OR (target_server_id is null AND server_id = server id).
     *
     * @param  Builder<Restore>  $query
     * @return Builder<Restore>
     */
    public function scopeExecutingOn(Builder $query, Server $server): Builder
    {
        return $query->where(function ($q) use ($server) {
            $q->where('target_server_id', $server->id)
                ->orWhere(function ($q2) use ($server) {
                    $q2->whereNull('target_server_id')
                        ->where('server_id', $server->id);
                });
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
            'status' => RestoreStatus::class,
            'restore_databases' => 'boolean',
            'restore_persistent' => 'boolean',
            'deploy_after_restore' => 'boolean',
            'progress_percent' => 'float',
            'progress_bytes_done' => 'integer',
            'progress_total_bytes' => 'integer',
            'progress_files_done' => 'integer',
            'progress_total_files' => 'integer',
            'include_paths' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return HasMany<Deployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }
}
