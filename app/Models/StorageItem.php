<?php

namespace App\Models;

use Database\Factories\StorageItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property int|null $size_bytes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['server_id', 'application_id', 'name', 'mount_path', 'size_bytes'])]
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

    /** @return HasMany<BackupPlanItem, $this> */
    public function backupPlanItems(): HasMany
    {
        return $this->hasMany(BackupPlanItem::class);
    }

    /** @return HasMany<DiskLayoutAdvisory, $this> */
    public function diskLayoutAdvisories(): HasMany
    {
        return $this->hasMany(DiskLayoutAdvisory::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }
}
