<?php

namespace App\Models;

use App\Enums\BackupStatus;
use App\Enums\DestinationCheckStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Concerns\HasBackupRestoreCounts;
use Database\Factories\BackupRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $backup_destination_id
 * @property int $server_id
 * @property string $path
 * @property string $driver
 * @property string|null $endpoint
 * @property string|null $bucket
 * @property string|null $region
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
    'driver',
    'endpoint',
    'bucket',
    'region',
    'repository_password',
    'keep_daily',
    'keep_weekly',
    'keep_monthly',
    'initialized_at',
    'last_checked_at',
    'last_check_status',
    'purged_at',
])]
#[Hidden(['repository_password'])]
class BackupRepository extends Model
{
    use HasBackupRestoreCounts;

    /** @use HasFactory<BackupRepositoryFactory> */
    use HasFactory;

    use SoftDeletes;

    /**
     * Pin the account's location onto the row at creation.
     *
     * This hook is the single writer of `driver`, `endpoint`, `bucket`, and
     * `region`: it fills any of them that are still null from the destination,
     * covering factories and every create path. The provisioner no longer
     * copies these values, so a row's location can never drift from the
     * account's at creation.
     */
    protected static function booted(): void
    {
        static::creating(function (self $repository): void {
            $destination = BackupDestination::query()->find($repository->backup_destination_id);

            if ($destination === null) {
                return;
            }

            foreach (['driver', 'endpoint', 'bucket', 'region'] as $field) {
                if ($repository->getAttribute($field) === null) {
                    $repository->setAttribute($field, $destination->getAttribute($field));
                }
            }
        });
    }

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

    public function hasInFlightBackup(): bool
    {
        return $this->backups()->inFlight()->exists();
    }

    public function hasInFlightRestore(): bool
    {
        return Restore::query()
            ->whereIn('backup_id', $this->backups()->select('id'))
            ->inFlight()
            ->exists();
    }

    public function recordCheck(DestinationCheckStatus $status): void
    {
        match ($status) {
            DestinationCheckStatus::INITIALIZED => $this->update([
                'last_check_status' => 'ok',
                'last_checked_at' => now(),
                'initialized_at' => $this->initialized_at ?? now(),
            ]),
            DestinationCheckStatus::UNINITIALIZED => $this->update([
                'last_check_status' => 'ok',
                'last_checked_at' => now(),
                'initialized_at' => null,
            ]),
            DestinationCheckStatus::FAILED => $this->update([
                'last_check_status' => 'error',
                'last_checked_at' => now(),
            ]),
        };
    }

    public function isOwnedBy(User|int $user): bool
    {
        return ($user instanceof User ? $user->getKey() : $user) === $this->server?->user_id;
    }

    public function isPreferredForServer(): bool
    {
        if ($this->server === null) {
            return false;
        }

        return $this->backup_destination_id === $this->server->preferred_backup_destination_id;
    }

    public function purgeRefusal(): ?string
    {
        if ($this->server->connection_status !== ServerConnectionStatus::CONNECTED) {
            return 'The repository server is not connected; reconnect the server before purging.';
        }

        if ($this->hasInFlightBackup()) {
            return 'A backup is queued or running for this repository; wait for it to finish before purging.';
        }

        if ($this->hasInFlightRestore()) {
            return 'A restore is queued or running for this repository; wait for it to finish before purging.';
        }

        return null;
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
            'purged_at' => 'datetime',
        ];
    }

    /**
     * Determine if the repository is in a purged state.
     *
     * A repository is considered purged when it has a purged_at timestamp
     * and no COMPLETED backup has a completed_at after the purged_at.
     */
    public function isPurged(): bool
    {
        if ($this->purged_at === null) {
            return false;
        }

        return ! $this->backups()
            ->where('status', BackupStatus::COMPLETED)
            ->where('completed_at', '>', $this->purged_at)
            ->exists();
    }

    /**
     * The repository's check status as a single display value.
     *
     * Three-way, derived from the persisted check columns — never a stored
     * enum of its own, so a row that has never been checked (both columns null)
     * reads as not-initialized instead of erroring on a null comparison.
     *
     * Returns 'purged' first when the repository has been purged and has no
     * completed backups after the purge.
     *
     * @return 'purged'|'error'|'initialized'|'not_initialized'
     */
    public function status(): string
    {
        if ($this->isPurged()) {
            return 'purged';
        }

        if ($this->last_check_status === 'error') {
            return 'error';
        }

        if ($this->initialized_at !== null) {
            return 'initialized';
        }

        return 'not_initialized';
    }
}
