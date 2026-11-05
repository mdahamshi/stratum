<?php

namespace App\Models;

use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property string $slug
 * @property string $name
 * @property string|null $container_name
 * @property string|null $image
 * @property string|null $runtime_env
 * @property string|null $verification_memory_limit
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['server_id', 'slug', 'name', 'container_name', 'image', 'metadata', 'runtime_env', 'compose_project', 'compose_working_dir', 'compose_config_files', 'verification_memory_limit'])]
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return HasMany<StorageItem, $this> */
    public function storageItems(): HasMany
    {
        return $this->hasMany(StorageItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'runtime_env' => 'array',
            'compose_config_files' => 'array',
        ];
    }
}
