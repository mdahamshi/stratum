<?php

namespace App\Models;

use App\Services\StorageDiscovery\ContainerFacts;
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
 * @property string|null $name_override
 * @property string|null $container_name
 * @property string|null $image
 * @property string|null $image_digest
 * @property string|null $runtime_env
 * @property array<string, mixed>|null $metadata
 * @property string|null $compose_project
 * @property string|null $compose_working_dir
 * @property array<string>|null $compose_config_files
 * @property string|null $compose_service
 * @property int|null $compose_container_number
 * @property string|null $identity_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 * @property Carbon|null $backup_excluded_at
 *
 * @method string displayName()
 */
#[Fillable(['server_id', 'slug', 'name', 'name_override', 'container_name', 'image', 'image_digest', 'metadata', 'runtime_env', 'compose_project', 'compose_working_dir', 'compose_config_files', 'compose_service', 'compose_container_number', 'identity_key', 'archived_at', 'backup_excluded_at'])]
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
            'archived_at' => 'datetime',
            'backup_excluded_at' => 'datetime',
        ];
    }

    /**
     * Get the display name for the application.
     *
     * Returns the user-authored override if set (non-empty), otherwise the computed name.
     */
    public function displayName(): string
    {
        return $this->name_override !== '' && $this->name_override !== null
            ? $this->name_override
            : $this->name;
    }

    /**
     * Apply the 13 container facts to this application.
     *
     * The field list is defined in ContainerFacts; this method only persists
     * the mapping, so no caller ever lists the 13 keys.
     */
    public function applyContainerFacts(ContainerFacts $facts): void
    {
        $this->update($facts->toArray());
    }
}
