<?php

namespace App\Models;

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use Database\Factories\BackupRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $backup_destination_id
 * @property int $server_id
 * @property string $path
 * @property string|null $repository_password
 * @property int $keep_daily
 * @property int $keep_weekly
 * @property int $keep_monthly
 * @property Carbon|null $initialized_at
 * @property Carbon|null $last_checked_at
 * @property string|null $last_check_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'backup_destination_id',
    'server_id',
    'path',
    'repository_password',
    'keep_daily',
    'keep_weekly',
    'keep_monthly',
    'initialized_at',
    'last_checked_at',
    'last_check_status',
])]
#[Hidden(['repository_password'])]
class BackupRepository extends Model
{
    /** @use HasFactory<BackupRepositoryFactory> */
    use HasFactory;

    /** @return BelongsTo<BackupDestination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'backup_destination_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class, 'repository_id');
    }

    public function purgeRefusal(): ?string
    {
        if ($this->server->connection_status !== ServerConnectionStatus::CONNECTED) {
            return 'The repository server is not connected; reconnect the server before purging.';
        }

        if ($this->backups()->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])->exists()) {
            return 'A backup is queued or running for this repository; wait for it to finish before purging.';
        }

        if ($this->backups()->whereHas('restores', fn ($q) => $q->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING]))->exists()) {
            return 'A restore is queued or running for this repository; wait for it to finish before purging.';
        }

        return null;
    }

    /**
     * The repository's check status as a single display value.
     *
     * Three-way, derived from the persisted check columns — never a stored
     * enum of its own, so a row that has never been checked (both columns null)
     * reads as not-initialized instead of erroring on a null comparison.
     *
     * @return 'error'|'initialized'|'not_initialized'
     */
    public function status(): string
    {
        if ($this->last_check_status === 'error') {
            return 'error';
        }

        if ($this->initialized_at !== null) {
            return 'initialized';
        }

        return 'not_initialized';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'repository_password' => 'encrypted',
            'keep_daily' => 'integer',
            'keep_weekly' => 'integer',
            'keep_monthly' => 'integer',
            'initialized_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }
}
