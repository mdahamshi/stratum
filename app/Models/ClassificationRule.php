<?php

namespace App\Models;

use App\Enums\DataNature;
use App\Enums\Tier;
use Database\Factories\ClassificationRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $application_slug
 * @property string $path_pattern
 * @property DataNature $data_nature
 * @property Tier $tier
 * @property int|null $confidence
 * @property string $reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['application_slug', 'path_pattern', 'data_nature', 'tier', 'confidence', 'reason'])]
class ClassificationRule extends Model
{
    /** @use HasFactory<ClassificationRuleFactory> */
    use HasFactory;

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
        ];
    }
}
