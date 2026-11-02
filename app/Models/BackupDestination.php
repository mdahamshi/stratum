<?php

namespace App\Models;

use App\Enums\BackupDriver;
use App\Models\Concerns\HasBackupRestoreCounts;
use Database\Factories\BackupDestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $driver
 * @property string|null $endpoint
 * @property string|null $bucket
 * @property string|null $region
 * @property string|null $access_key
 * @property string|null $secret_key
 * @property string|null $path_prefix
 * @property int $keep_daily
 * @property int $keep_weekly
 * @property int $keep_monthly
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_id',
    'name',
    'driver',
    'endpoint',
    'bucket',
    'region',
    'access_key',
    'secret_key',
    'path_prefix',
    'keep_daily',
    'keep_weekly',
    'keep_monthly',
])]
#[Hidden(['access_key', 'secret_key'])]
class BackupDestination extends Model
{
    use HasBackupRestoreCounts;

    /** @use HasFactory<BackupDestinationFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasManyThrough<Backup, BackupRepository, $this> */
    public function backups(): HasManyThrough
    {
        return $this->hasManyThrough(Backup::class, BackupRepository::class, 'backup_destination_id', 'repository_id');
    }

    /** @return HasMany<BackupRepository, $this> */
    public function repositories(): HasMany
    {
        return $this->hasMany(BackupRepository::class, 'backup_destination_id');
    }

    public function getDriverEnum(): BackupDriver
    {
        return BackupDriver::tryFrom($this->driver) ?? BackupDriver::S3;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'keep_daily' => 'integer',
            'keep_weekly' => 'integer',
            'keep_monthly' => 'integer',
        ];
    }
}
