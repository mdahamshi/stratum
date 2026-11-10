<?php

namespace App\Models;

use App\Enums\Policy;
use Database\Factories\BackupPlanItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $plan_id
 * @property int $storage_item_id
 * @property int|null $classification_id
 * @property Policy $policy
 * @property bool $included
 * @property int|null $size_bytes
 * @property string|null $reason
 * @property array<int, array{path: string, reason: string|null}>|null $excludes
 * @property string|null $deploy_source_path
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['plan_id', 'storage_item_id', 'classification_id', 'policy', 'included', 'size_bytes', 'reason', 'excludes', 'deploy_source_path'])]
class BackupPlanItem extends Model
{
    /** @use HasFactory<BackupPlanItemFactory> */
    use HasFactory;

    /** @return BelongsTo<BackupPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(BackupPlan::class, 'plan_id');
    }

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
    }

    /** @return BelongsTo<Classification, $this> */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class);
    }

    /**
     * Get the mount path from the related storage item.
     */
    public function getMountPathAttribute(): ?string
    {
        return $this->storageItem?->mount_path;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'policy' => Policy::class,
            'included' => 'boolean',
            'size_bytes' => 'integer',
            'excludes' => 'array',
        ];
    }
}
