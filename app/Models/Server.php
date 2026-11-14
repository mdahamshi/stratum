<?php

namespace App\Models;

use App\Enums\ServerConnectionStatus;
use App\Services\Backup\BackupExclusionSet;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $hostname
 * @property int $ssh_port
 * @property string $ssh_user
 * @property int|null $ssh_key_id
 * @property int|null $preferred_backup_destination_id
 * @property ServerConnectionStatus $connection_status
 * @property string|null $last_scan_error
 * @property string|null $host_key_fingerprint
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, VerificationRun> $verificationRuns
 * @property-read Collection<int, RecoveryScore> $recoveryScores
 * @property-read Collection<int, Alert> $alerts
 * @property-read Collection<int, DailyMetricSnapshot> $metricSnapshots
 */
#[Fillable(['user_id', 'name', 'hostname', 'ssh_port', 'ssh_user', 'ssh_key_id', 'preferred_backup_destination_id', 'connection_status', 'last_scan_error', 'host_key_fingerprint'])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<UserSshKey, $this> */
    public function sshKey(): BelongsTo
    {
        return $this->belongsTo(UserSshKey::class, 'ssh_key_id');
    }

    /** @return BelongsTo<BackupDestination, $this> */
    public function preferredBackupDestination(): BelongsTo
    {
        return $this->belongsTo(BackupDestination::class, 'preferred_backup_destination_id');
    }

    /** @return HasMany<HostFact, $this> */
    public function hostFacts(): HasMany
    {
        return $this->hasMany(HostFact::class);
    }

    /** @return HasMany<Application, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** @return HasMany<StorageItem, $this> */
    public function storageItems(): HasMany
    {
        return $this->hasMany(StorageItem::class);
    }

    /**
     * Stale storage items for display, filtered by the given exclusion set.
     *
     * Runs the shared stale-for-display query plus the residual exclusion
     * filter (archived applications and backup-excluded applications) so both
     * the show and plan pages delegate to a single home. Eager-load relations
     * may be passed via $with to preserve each call site's loading delta.
     *
     * @param  array<int, string>  $with
     * @return Collection<int, StorageItem>
     */
    public function staleItemsForDisplay(BackupExclusionSet $set, array $with = []): Collection
    {
        $query = $this->storageItems();

        if ($with !== []) {
            $query->with($with);
        }

        return $query
            ->staleForDisplay()
            ->orderBy('mount_path')
            ->get()
            ->filter(function (StorageItem $item) use ($set): bool {
                if ($item->application !== null && $set->excludes($item->application)) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    /** @return HasMany<BackupPlan, $this> */
    public function backupPlans(): HasMany
    {
        return $this->hasMany(BackupPlan::class);
    }

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * Get the preferred backup destination if it exists and belongs to the given user.
     */
    public function resolvablePreferredDestination(User $user): ?BackupDestination
    {
        if (! $this->preferred_backup_destination_id) {
            return null;
        }

        $destination = $this->preferredBackupDestination;

        if (! $destination) {
            return null;
        }

        if ($destination->user_id !== $user->id) {
            return null;
        }

        return $destination;
    }

    /** @return HasMany<VerificationRun, $this> */
    public function verificationRuns(): HasMany
    {
        return $this->hasMany(VerificationRun::class);
    }

    /** @return HasMany<RecoveryScore, $this> */
    public function recoveryScores(): HasMany
    {
        return $this->hasMany(RecoveryScore::class);
    }

    /** @return HasMany<DiskUsageSnapshot, $this> */
    public function diskUsageSnapshots(): HasMany
    {
        return $this->hasMany(DiskUsageSnapshot::class);
    }

    /** @return HasMany<Alert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    /** @return HasMany<DailyMetricSnapshot, $this> */
    public function metricSnapshots(): HasMany
    {
        return $this->hasMany(DailyMetricSnapshot::class);
    }

    /** @return HasMany<Report, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ssh_port' => 'integer',
            'preferred_backup_destination_id' => 'integer',
            'connection_status' => ServerConnectionStatus::class,
        ];
    }
}
