<?php

namespace App\Models;

use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use Database\Factories\DiskLayoutAdvisoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $storage_item_id
 * @property ProxmoxGuestType|null $proxmox_guest_type
 * @property DiskLayoutAdvisoryStatus $status
 * @property string|null $script_content
 * @property string|null $host_script_content
 * @property string|null $guest_script_content
 * @property Carbon|null $generated_at
 * @property Carbon|null $host_confirmed_at
 * @property Carbon|null $confirmed_run_at
 * @property int|null $last_restore_safety_result_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'storage_item_id',
    'proxmox_guest_type',
    'status',
    'script_content',
    'host_script_content',
    'guest_script_content',
    'generated_at',
    'host_confirmed_at',
    'confirmed_run_at',
    'last_restore_safety_result_id',
])]
class DiskLayoutAdvisory extends Model
{
    /** @use HasFactory<DiskLayoutAdvisoryFactory> */
    use HasFactory;

    /** @return BelongsTo<StorageItem, $this> */
    public function storageItem(): BelongsTo
    {
        return $this->belongsTo(StorageItem::class);
    }

    /** @return BelongsTo<VerificationRun, $this> */
    public function lastRestoreSafetyResult(): BelongsTo
    {
        return $this->belongsTo(VerificationRun::class, 'last_restore_safety_result_id');
    }

    /**
     * Scope a query to only include advisories that are not stale.
     *
     * A stale advisory no longer meets the escalation condition and must not
     * contribute to restore-safety scoring or be exercised by a safety run.
     *
     * @param  Builder<DiskLayoutAdvisory>  $query
     * @return Builder<DiskLayoutAdvisory>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', DiskLayoutAdvisoryStatus::STALE);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proxmox_guest_type' => ProxmoxGuestType::class,
            'status' => DiskLayoutAdvisoryStatus::class,
            'generated_at' => 'datetime',
            'host_confirmed_at' => 'datetime',
            'confirmed_run_at' => 'datetime',
        ];
    }
}
