<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * `resource_type` and `resource_id` are deliberate machine-readable provenance,
 * written on every entry for future per-resource filtering/linking. They are
 * unconsumed by design today (the viewer renders `resource_label` and filters
 * by action/result/user/date) and must not be dropped or unwritten.
 *
 * @property int $id
 * @property int|null $user_id
 * @property AuditAction $action
 * @property string $resource_type
 * @property int|null $resource_id
 * @property string $resource_label
 * @property string|null $ip_address
 * @property AuditResult $result
 * @property array<string, mixed>|null $context
 * @property Carbon|null $created_at
 */
#[Fillable([
    'user_id',
    'action',
    'resource_type',
    'resource_id',
    'resource_label',
    'ip_address',
    'result',
    'context',
])]
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'result' => AuditResult::class,
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
