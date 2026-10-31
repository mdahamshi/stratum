<?php

namespace App\Models;

use App\Enums\DataNature;
use App\Enums\Tier;
use Database\Factories\ClassificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $storage_item_id
 * @property DataNature $data_nature
 * @property Tier $tier
 * @property int|null $confidence
 * @property string|null $reason
 * @property array<int, array{path: string, reason: string|null}>|null $excludes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['storage_item_id', 'data_nature', 'tier', 'confidence', 'reason', 'excludes'])]
class Classification extends Model
{
    /** @use HasFactory<ClassificationFactory> */
    use HasFactory;

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
    }

    /** @return HasMany<UserClassificationCorrection, $this> */
    public function userClassificationCorrections(): HasMany
    {
        return $this->hasMany(UserClassificationCorrection::class, 'source_classification_resolution_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data_nature' => DataNature::class,
            'tier' => Tier::class,
            'confidence' => 'integer',
            'excludes' => 'array',
        ];
    }
}
