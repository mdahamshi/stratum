<?php

namespace App\Models;

use App\Enums\RestoreStatus;
use Database\Factories\RestoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property int $backup_id
 * @property RestoreStatus $status
 * @property bool $restore_databases
 * @property bool $restore_persistent
 * @property string|null $target_path
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'backup_id',
    'status',
    'restore_databases',
    'restore_persistent',
    'target_path',
    'error',
    'started_at',
    'completed_at',
])]
class Restore extends Model
{
    /** @use HasFactory<RestoreFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Backup, $this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RestoreStatus::class,
            'restore_databases' => 'boolean',
            'restore_persistent' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
