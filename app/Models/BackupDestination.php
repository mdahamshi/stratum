<?php

namespace App\Models;

use Database\Factories\BackupDestinationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $driver
 * @property string|null $endpoint
 * @property string|null $bucket
 * @property string|null $region
 * @property string|null $access_key
 * @property string|null $secret_key
 * @property string|null $repository
 * @property string|null $repository_password
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'driver',
    'endpoint',
    'bucket',
    'region',
    'access_key',
    'secret_key',
    'repository',
    'repository_password',
])]
#[Hidden(['access_key', 'secret_key', 'repository_password'])]
class BackupDestination extends Model
{
    /** @use HasFactory<BackupDestinationFactory> */
    use HasFactory;

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }
}
