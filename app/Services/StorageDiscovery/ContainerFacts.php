<?php

namespace App\Services\StorageDiscovery;

use App\Models\Application;

/**
 * Value object representing the 13 container facts used throughout discovery
 * and identity merging.
 *
 * The 13 keys are defined once here to avoid drift between discovery, merging,
 * and the Application model's persisted columns.
 */
class ContainerFacts
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<string>|array<string, string>|null  $runtimeEnv
     * @param  array<string>|null  $composeConfigFiles
     */
    public function __construct(
        public readonly string $containerName,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $image,
        public readonly ?string $imageDigest,
        public readonly array $metadata,
        public readonly ?array $runtimeEnv,
        public readonly ?string $composeProject,
        public readonly ?string $composeWorkingDir,
        public readonly ?array $composeConfigFiles,
        public readonly ?string $composeService,
        public readonly ?int $composeContainerNumber,
        public readonly ?string $identityKey,
    ) {}

    /**
     * Build ContainerFacts from a parsed container record (ContainerMountParser::parse output)
     * plus the resolved slug, name, and identity key.
     *
     * @param  array{container_name: string, image: string, image_id: string|null, image_digest: string|null, labels: array<string, string>, env: list<string>, mounts: list<array{type: string, name: string, source: string, destination: string}>, slug: string}  $container
     */
    public static function fromContainer(
        array $container,
        string $slug,
        string $name,
        ?string $identityKey
    ): self {
        $containerLabels = $container['labels'];
        $composeProject = $containerLabels['com.docker.compose.project'] ?? null;
        $composeWorkingDir = $containerLabels['com.docker.compose.project.working_dir'] ?? null;
        $composeConfigFiles = isset($containerLabels['com.docker.compose.project.config_files'])
            ? array_map('trim', explode(',', $containerLabels['com.docker.compose.project.config_files']))
            : null;
        $composeService = $containerLabels['com.docker.compose.service'] ?? null;
        $composeContainerNumber = $containerLabels['com.docker.compose.container-number'] ?? null;

        return new self(
            containerName: $container['container_name'],
            slug: $slug,
            name: $name,
            image: $container['image'],
            imageDigest: $container['image_digest'] ?? null,
            metadata: ['labels' => $container['labels']],
            runtimeEnv: $container['env'],
            composeProject: $composeProject,
            composeWorkingDir: $composeWorkingDir,
            composeConfigFiles: $composeConfigFiles,
            composeService: $composeService,
            composeContainerNumber: $composeContainerNumber !== null ? (int) $composeContainerNumber : null,
            identityKey: $identityKey,
        );
    }

    /**
     * Build ContainerFacts from an existing Application row.
     */
    public static function fromApplication(Application $app): self
    {
        return new self(
            containerName: $app->container_name ?? '',
            slug: $app->slug,
            name: $app->name,
            image: $app->image ?? '',
            imageDigest: $app->image_digest,
            metadata: $app->getAttribute('metadata') ?? [],
            runtimeEnv: $app->getAttribute('runtime_env'),
            composeProject: $app->compose_project,
            composeWorkingDir: $app->compose_working_dir,
            composeConfigFiles: $app->getAttribute('compose_config_files'),
            composeService: $app->compose_service,
            composeContainerNumber: $app->compose_container_number,
            identityKey: $app->identity_key,
        );
    }

    /**
     * Convert to array for persistence (matches Application::applyContainerFacts signature).
     *
     * @return array{
     *     container_name: string,
     *     slug: string,
     *     name: string,
     *     image: string,
     *     image_digest: string|null,
     *     metadata: array<string, mixed>,
     *     runtime_env: list<string>|array<string, string>|null,
     *     compose_project: string|null,
     *     compose_working_dir: string|null,
     *     compose_config_files: array<string>|null,
     *     compose_service: string|null,
     *     compose_container_number: int|null,
     *     identity_key: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'container_name' => $this->containerName,
            'slug' => $this->slug,
            'name' => $this->name,
            'image' => $this->image,
            'image_digest' => $this->imageDigest,
            'metadata' => $this->metadata,
            'runtime_env' => $this->runtimeEnv,
            'compose_project' => $this->composeProject,
            'compose_working_dir' => $this->composeWorkingDir,
            'compose_config_files' => $this->composeConfigFiles,
            'compose_service' => $this->composeService,
            'compose_container_number' => $this->composeContainerNumber,
            'identity_key' => $this->identityKey,
        ];
    }
}
