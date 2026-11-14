<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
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

    /**
     * Scope to find restores that have a SUCCEEDED deployment with binds_restore_tree true or null.
     * These restores cannot have their trees deleted/swept because a deployed stack may still use them.
     *
     * @param  Builder<Restore>  $query
     * @return Builder<Restore>
     */
    public function scopeHasSucceededDeployment(Builder $query): Builder
    {
        // Query-side encoding of the succeeded-deployment-binds predicate.
        // The other encoding lives in hasSucceededDeployment()'s loaded-branch
        // collection form (deployments->contains with !== false); its semantics
        // differ legitimately on the loaded relation, so it is not delegated.
        return $query->whereHas('deployments', function ($q) {
            $q->where('status', DeploymentStatus::SUCCEEDED)
                ->where(function ($q2) {
                    $q2->where('binds_restore_tree', true)
                        ->orWhereNull('binds_restore_tree');
                });
        });
    }

    /**
     * Check if this restore has a SUCCEEDED deployment with binds_restore_tree true or null.
     * Uses the loaded deployments relationship if available, otherwise queries the database.
     */
    public function hasSucceededDeployment(): bool
    {
        if ($this->relationLoaded('deployments')) {
            // Loaded-branch encoding: collection form on the already-loaded
            // relation. Its semantics differ legitimately (uses !== false
            // rather than an explicit true-or-null check), so it is NOT
            // delegated to the scope. See scopeHasSucceededDeployment for the
            // query-side encoding.
            return $this->deployments->contains(function ($deployment) {
                return $deployment->status === DeploymentStatus::SUCCEEDED
                    && $deployment->binds_restore_tree !== false;
            });
        }

        return self::query()->whereKey($this->getKey())->hasSucceededDeployment()->exists();
    }

    /**
     * Check if this restore has a SUCCEEDED deployment with binds_restore_tree === true.
     * A true flag means the deployed stack genuinely binds the restore tree and blocks deletion unconditionally.
     */
    public function hasSucceededDeploymentWithTrueFlag(): bool
    {
        if ($this->relationLoaded('deployments')) {
            return $this->deployments->contains(function ($deployment) {
                return $deployment->status === DeploymentStatus::SUCCEEDED
                    && $deployment->binds_restore_tree === true;
            });
        }

        return $this->deployments()
            ->where('status', DeploymentStatus::SUCCEEDED)
            ->where('binds_restore_tree', true)
            ->exists();
    }

    /**
     * Check if this restore is blocked ONLY by null-flag SUCCEEDED deployments.
     * Returns true if there are SUCCEEDED deployments with binds_restore_tree === null
     * AND no SUCCEEDED deployments with binds_restore_tree === true.
     * These are legacy rows that predate the binds_restore_tree flag.
     */
    public function hasSucceededDeploymentWithOnlyNullFlag(): bool
    {
        if ($this->relationLoaded('deployments')) {
            $hasTrueFlag = $this->deployments->contains(function ($deployment) {
                return $deployment->status === DeploymentStatus::SUCCEEDED
                    && $deployment->binds_restore_tree === true;
            });

            if ($hasTrueFlag) {
                return false;
            }

            return $this->deployments->contains(function ($deployment) {
                return $deployment->status === DeploymentStatus::SUCCEEDED
                    && $deployment->binds_restore_tree === null;
            });
        }

        // Query: has SUCCEEDED with null AND NOT has SUCCEEDED with true
        $hasNullFlag = $this->deployments()
            ->where('status', DeploymentStatus::SUCCEEDED)
            ->whereNull('binds_restore_tree')
            ->exists();

        if (! $hasNullFlag) {
            return false;
        }

        $hasTrueFlag = $this->deployments()
            ->where('status', DeploymentStatus::SUCCEEDED)
            ->where('binds_restore_tree', true)
            ->exists();

        return ! $hasTrueFlag;
    }
}
