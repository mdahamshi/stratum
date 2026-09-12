<?php

namespace App\Models;

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Tier;
use Database\Factories\UserClassificationCorrectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $path_signature
 * @property DataNature $data_nature
 * @property Tier $original_tier
 * @property int|null $source_classification_resolution_id
 * @property int|null $size_bytes
 * @property MountType|null $mount_type
 * @property string|null $host_os
 * @property string|null $host_application
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_id',
    'path_signature',
    'data_nature',
    'original_tier',
    'source_classification_resolution_id',
    'size_bytes',
    'mount_type',
    'host_os',
    'host_application',
])]
class UserClassificationCorrection extends Model
{
    /** @use HasFactory<UserClassificationCorrectionFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Classification, $this> */
    public function sourceClassificationResolution(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'source_classification_resolution_id');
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
            'original_tier' => Tier::class,
            'mount_type' => MountType::class,
        ];
    }
}
