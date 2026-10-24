<?php

namespace App\Models;

use Database\Factories\DiskUsageSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property string|null $filesystem
 * @property string $mount_target
 * @property int $used_bytes
 * @property int $total_bytes
 * @property Carbon $recorded_at
 * @property-read Server $server
 */
#[Fillable(['server_id', 'filesystem', 'mount_target', 'used_bytes', 'total_bytes', 'recorded_at'])]
class DiskUsageSnapshot extends Model
{
    /** @use HasFactory<DiskUsageSnapshotFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'used_bytes' => 'integer',
            'total_bytes' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }
}
