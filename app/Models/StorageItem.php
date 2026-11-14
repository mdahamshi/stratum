<?php

namespace App\Models;

use App\Enums\MountType;
use App\Enums\SizeUnresolvedReason;
use Database\Factories\StorageItemFactory;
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
 * @property int|null $application_id
 * @property string $name
 * @property string $mount_path
 * @property string|null $host_path
 * @property string|null $docker_volume_name
 * @property string|null $backup_policy_declaration
 * @property MountType|null $mount_type
 * @property int|null $size_bytes
 * @property SizeUnresolvedReason|null $size_unresolved_reason
 * @property array<int, string>|null $cache_dir_hits
 * @property int|null $file_count
 * @property int|null $recently_modified_file_count
 * @property bool $is_tmpfs
 * @property bool $is_not_backable
 * @property bool $plan_skip
 * @property bool $is_stale
 * @property Carbon|null $stale_since
 * @property string $mount_scope
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'application_id',
    'name',
    'mount_path',
    'host_path',
    'docker_volume_name',
    'backup_policy_declaration',
    'mount_type',
    'size_bytes',
    'size_unresolved_reason',
    'cache_dir_hits',
    'file_count',
    'recently_modified_file_count',
    'is_tmpfs',
    'is_not_backable',
    'plan_skip',
    'is_stale',
    'stale_since',
    'mount_scope',
])]
class StorageItem extends Model
{
    /** @use HasFactory<StorageItemFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** @return HasMany<Classification, $this> */
    public function classifications(): HasMany
    {
        return $this->hasMany(Classification::class);
    }

    /** @return HasMany<DiskLayoutAdvisory, $this> */
    public function diskLayoutAdvisories(): HasMany
    {
        return $this->hasMany(DiskLayoutAdvisory::class);
    }

    /** @return HasMany<StorageItemSizeSnapshot, $this> */
    public function sizeSnapshots(): HasMany
    {
        return $this->hasMany(StorageItemSizeSnapshot::class);
    }

    /**
     * Scope for stale storage items that should be displayed to the user.
     *
     * Filters:
     *   - is_stale = true
     *   - application not archived (archived_at IS NULL or no application)
     *
     * is_not_backable is intentionally NOT a filter — a stale mount renders
     * with its frozen verdict regardless of backability, per the task-947
     * design.
     *
     * The exclusion set filter (backup_excluded_at / ComposeStack exclusion)
     * is applied in the computed property after the scope, as it requires
     * the resolved BackupExclusionSet which is request-scoped.
     *
     * @param  Builder<StorageItem>  $query
     * @return Builder<StorageItem>
     */
    public function scopeStaleForDisplay(Builder $query): Builder
    {
        return $query->where('is_stale', true)
            ->where(function (Builder $q) {
                $q->whereNull('application_id')
                    ->orWhereHas('application', fn (Builder $aq) => $aq->whereNull('archived_at'));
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
            'mount_type' => MountType::class,
            'size_bytes' => 'integer',
            'size_unresolved_reason' => SizeUnresolvedReason::class,
            'cache_dir_hits' => 'array',
            'file_count' => 'integer',
            'recently_modified_file_count' => 'integer',
            'is_tmpfs' => 'boolean',
            'is_not_backable' => 'boolean',
            'plan_skip' => 'boolean',
            'is_stale' => 'boolean',
            'stale_since' => 'datetime',
            'mount_scope' => 'string',
        ];
    }
}
