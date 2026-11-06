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
 * @property string|null $name_override
 * @property string|null $container_name
 * @property string|null $image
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
 *
 * @method string displayName()
 */
#[Fillable(['server_id', 'slug', 'name', 'name_override', 'container_name', 'image', 'metadata', 'runtime_env', 'compose_project', 'compose_working_dir', 'compose_config_files', 'compose_service', 'compose_container_number', 'identity_key'])]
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
     * Apply the 12 container facts to this application.
     *
     * The field list itself lives in the source builders
     * (containerFactsFromContainer / containerFactsFromApplication); this
     * method only persists the mapping, so no caller ever lists the 12 keys.
     *
     * @param  array{
     *      container_name: string,
     *      slug: string,
     *      name: string,
     *      image: string,
     *      metadata: array<string, mixed>,
     *      runtime_env: list<string>|array<string, string>|null,
     *      compose_project: string|null,
     *      compose_working_dir: string|null,
     *      compose_config_files: array<string>|null,
     *      compose_service: string|null,
     *      compose_container_number: int|null,
     *      identity_key: string|null
     *  }  $facts
     */
    public function applyContainerFacts(array $facts): void
    {
        $this->update($facts);
    }

    /**
     * Build the 12 container facts from a parsed container record
     * (ContainerMountParser::parse output) plus the resolved slug, name, and
     * identity key. This is the single home of the container-fact field list.
     *
     * @param  array{container_name: string, image: string, labels: array<string, string>, env: list<string>, mounts: list<array{type: string, name: string, source: string, destination: string}>, slug: string}  $container
     * @return array{container_name: string, slug: string, name: string, image: string, metadata: array<string, mixed>, runtime_env: list<string>, compose_project: string|null, compose_working_dir: string|null, compose_config_files: array<string>|null, compose_service: string|null, compose_container_number: int|null, identity_key: string|null}
     */
    public static function containerFactsFromContainer(
        array $container,
        string $slug,
        string $name,
        ?string $identityKey
    ): array {
        $containerLabels = $container['labels'];
        $composeProject = $containerLabels['com.docker.compose.project'] ?? null;
        $composeWorkingDir = $containerLabels['com.docker.compose.project.working_dir'] ?? null;
        $composeConfigFiles = isset($containerLabels['com.docker.compose.project.config_files'])
            ? array_map('trim', explode(',', $containerLabels['com.docker.compose.project.config_files']))
            : null;
        $composeService = $containerLabels['com.docker.compose.service'] ?? null;
        $composeContainerNumber = $containerLabels['com.docker.compose.container-number'] ?? null;

        return [
            'container_name' => $container['container_name'],
            'slug' => $slug,
            'name' => $name,
            'image' => $container['image'],
            'metadata' => ['labels' => $container['labels']],
            'runtime_env' => $container['env'],
            'compose_project' => $composeProject,
            'compose_working_dir' => $composeWorkingDir,
            'compose_config_files' => $composeConfigFiles,
            'compose_service' => $composeService,
            'compose_container_number' => $composeContainerNumber !== null ? (int) $composeContainerNumber : null,
            'identity_key' => $identityKey,
        ];
    }

    /**
     * Build the 12 container facts from an existing Application row, e.g. to
     * copy a new discovery row's facts onto the merge candidate without the
     * call site listing the keys.
     *
     * @return array{container_name: string|null, slug: string, name: string, image: string|null, metadata: array<string, mixed>|null, runtime_env: list<string>|array<string, string>|null, compose_project: string|null, compose_working_dir: string|null, compose_config_files: array<string>|null, compose_service: string|null, compose_container_number: int|null, identity_key: string|null}
     */
    public static function containerFactsFromApplication(Application $app): array
    {
        return [
            'container_name' => $app->container_name,
            'slug' => $app->slug,
            'name' => $app->name,
            'image' => $app->image,
            'metadata' => $app->getAttribute('metadata'),
            'runtime_env' => $app->getAttribute('runtime_env'),
            'compose_project' => $app->compose_project,
            'compose_working_dir' => $app->compose_working_dir,
            'compose_config_files' => $app->getAttribute('compose_config_files'),
            'compose_service' => $app->compose_service,
            'compose_container_number' => $app->compose_container_number,
            'identity_key' => $app->identity_key,
        ];
    }
}
