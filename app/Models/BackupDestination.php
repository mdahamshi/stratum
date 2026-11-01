<?php

namespace App\Models;

use App\Enums\BackupDriver;
use Database\Factories\BackupDestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property string|null $repository
 * @property string|null $repository_password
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
    'repository',
    'repository_password',
    'keep_daily',
    'keep_weekly',
    'keep_monthly',
])]
#[Hidden(['access_key', 'secret_key', 'repository_password'])]
class BackupDestination extends Model
{
    /** @use HasFactory<BackupDestinationFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        // Explicit FK: the guess would be `backup_destination_id`, but the
        // column is `destination_id` (2026_09_01_000010) — same shape as
        // UserSshKey::servers().
        return $this->hasMany(Backup::class, 'destination_id');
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
            'repository_password' => 'encrypted',
            'keep_daily' => 'integer',
            'keep_weekly' => 'integer',
            'keep_monthly' => 'integer',
        ];
    }
}
