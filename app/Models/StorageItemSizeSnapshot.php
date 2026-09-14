<?php

namespace App\Models;

use Database\Factories\StorageItemSizeSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $storage_item_id
 * @property int $size_bytes
 * @property Carbon $recorded_at
 * @property-read StorageItem $storageItem
 */
#[Fillable(['storage_item_id', 'size_bytes', 'recorded_at'])]
class StorageItemSizeSnapshot extends Model
{
    /** @use HasFactory<StorageItemSizeSnapshotFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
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
            'recorded_at' => 'datetime',
        ];
    }
}
