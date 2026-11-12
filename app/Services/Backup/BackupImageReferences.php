<?php

namespace App\Services\Backup;

use App\Models\Application;
use App\Models\Backup;
use Illuminate\Support\Collection;

/**
 * Handles capturing and resolving container image references during backup.
 *
 * Manifest shape additions:
 * - 'images': list of captured container image entries (one per parsed container)
 * - 'images_capture': array{status: 'ok'|'failed', reason: string|null}
 *
 * Each image entry has keys:
 * - application_id (int|null): matched Application row id
 * - container_name (string)
 * - compose_project (string|null)
 * - compose_working_dir (string|null)
 * - compose_service (string|null)
 * - image (string): image reference from docker inspect (Config.Image)
 * - image_digest (string|null): first RepoDigests entry from docker inspect
 * - image_id (string|null): container inspect's sha256 Image field
 */
final class BackupImageReferences
{
    /** @var list<array{application_id: int|null, container_name: string, compose_project: string|null, compose_working_dir: string|null, compose_service: string|null, image: string, image_digest: string|null, image_id: string|null}> */
    private array $entries;

    /**
     * @param  list<array{application_id: int|null, container_name: string, compose_project: string|null, compose_working_dir: string|null, compose_service: string|null, image: string, image_digest: string|null, image_id: string|null}>  $entries
     */
    private function __construct(array $entries)
    {
        $this->entries = $entries;
    }

    /**
     * Capture image references from parsed container data and match to Applications.
     *
     * @param  list<array<string, mixed>>  $containers
     * @param  Collection<int, Application>  $applications
     * @return list<array{application_id: int|null, container_name: string, compose_project: string|null, compose_working_dir: string|null, compose_service: string|null, image: string, image_digest: string|null, image_id: string|null}>
     */
    public static function capture(array $containers, Collection $applications): array
    {
        // Build lookup by container_name
        $appsByContainerName = [];
        foreach ($applications as $application) {
            if ($application->container_name !== null) {
                $appsByContainerName[$application->container_name] = $application;
            }
        }

        $entries = [];
        foreach ($containers as $container) {
            $containerName = $container['container_name'];
            $application = $appsByContainerName[$containerName] ?? null;

            $entries[] = [
                'application_id' => $application?->id,
                'container_name' => $containerName,
                'compose_project' => $container['compose_project'],
                'compose_working_dir' => $container['compose_working_dir'],
                'compose_service' => $container['compose_service'],
                'image' => $container['image'],
                'image_digest' => $container['image_digest'],
                'image_id' => (array_key_exists('image_id', $container) && is_string($container['image_id']) && $container['image_id'] !== '')
                    ? $container['image_id']
                    : null,
            ];
        }

        return $entries;
    }

    /**
     * Create instance from backup manifest.
     */
    public static function fromBackup(Backup $backup): self
    {
        $entries = $backup->manifest['images'] ?? [];

        return new self($entries);
    }

    /**
     * Create instance from captured entries array.
     *
     * @param  list<array{application_id: int|null, container_name: string, compose_project: string|null, compose_working_dir: string|null, compose_service: string|null, image: string, image_digest: string|null, image_id: string|null}>  $entries
     */
    public static function fromEntries(array $entries): self
    {
        return new self($entries);
    }

    /**
     * Resolve the best image reference for an application.
     *
     * Resolution order:
     * 1. Manifest entry matched by application_id → image_digest
     * 2. Manifest entry matched by container_name → image_digest
     * 3. Manifest entry matched by compose_project + compose_working_dir + compose_service → image_digest
     * 4. Manifest entry matched by compose_service → image_digest
     * 5. Application.image_digest
     * 6. Manifest entry matched by application_id → image
     * 7. Manifest entry matched by container_name → image
     * 8. Manifest entry matched by compose_project + compose_working_dir + compose_service → image
     * 9. Manifest entry matched by compose_service → image
     * 10. Application.image
     * 11. Empty string
     */
    public function referenceFor(Application $application): string
    {
        // 1. Match by application_id -> image_digest
        foreach ($this->entries as $entry) {
            if ($entry['application_id'] !== null
                && $entry['application_id'] === $application->id
                && $entry['image_digest'] !== null
                && $entry['image_digest'] !== '') {
                return $entry['image_digest'];
            }
        }

        // 2. Match by container_name -> image_digest
        if ($application->container_name !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['container_name'] === $application->container_name
                    && $entry['image_digest'] !== null
                    && $entry['image_digest'] !== '') {
                    return $entry['image_digest'];
                }
            }
        }

        // 3. Match by compose_project + compose_working_dir + compose_service -> image_digest
        if ($application->compose_project !== null
            && $application->compose_working_dir !== null
            && $application->compose_service !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['compose_project'] === $application->compose_project
                    && $entry['compose_working_dir'] === $application->compose_working_dir
                    && $entry['compose_service'] === $application->compose_service
                    && $entry['image_digest'] !== null
                    && $entry['image_digest'] !== '') {
                    return $entry['image_digest'];
                }
            }
        }

        // 4. Match by compose_service -> image_digest
        if ($application->compose_service !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['compose_service'] === $application->compose_service
                    && $entry['image_digest'] !== null
                    && $entry['image_digest'] !== '') {
                    return $entry['image_digest'];
                }
            }
        }

        // 5. Application.image_digest
        if ($application->image_digest !== null && $application->image_digest !== '') {
            return $application->image_digest;
        }

        // 6. Match by application_id -> image
        foreach ($this->entries as $entry) {
            if ($entry['application_id'] !== null
                && $entry['application_id'] === $application->id
                && $entry['image'] !== '') {
                return $entry['image'];
            }
        }

        // 7. Match by container_name -> image
        if ($application->container_name !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['container_name'] === $application->container_name
                    && $entry['image'] !== '') {
                    return $entry['image'];
                }
            }
        }

        // 8. Match by compose_project + compose_working_dir + compose_service -> image
        if ($application->compose_project !== null
            && $application->compose_working_dir !== null
            && $application->compose_service !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['compose_project'] === $application->compose_project
                    && $entry['compose_working_dir'] === $application->compose_working_dir
                    && $entry['compose_service'] === $application->compose_service
                    && $entry['image'] !== '') {
                    return $entry['image'];
                }
            }
        }

        // 9. Match by compose_service -> image
        if ($application->compose_service !== null) {
            foreach ($this->entries as $entry) {
                if ($entry['compose_service'] === $application->compose_service
                    && $entry['image'] !== '') {
                    return $entry['image'];
                }
            }
        }

        // 10. Application.image
        if ($application->image !== null && $application->image !== '') {
            return $application->image;
        }

        // 11. No match
        return '';
    }

    /**
     * Get compose_service => digest for entries matching project/working dir.
     *
     * Skips entries with empty or null digests.
     *
     * @return array<string, string>
     */
    public function serviceDigests(?string $project, ?string $workingDir): array
    {
        $result = [];

        foreach ($this->entries as $entry) {
            $matchProject = $project === null || $entry['compose_project'] === $project;
            $matchWorkingDir = $workingDir === null || $entry['compose_working_dir'] === $workingDir;

            if (! $matchProject || ! $matchWorkingDir) {
                continue;
            }

            $digest = $entry['image_digest'];
            $service = $entry['compose_service'];

            if ($digest !== null && $digest !== '' && $service !== null && $service !== '') {
                $result[$service] = $digest;
            }
        }

        return $result;
    }

    /**
     * Get compose_service => image_id for entries matching project/working dir.
     *
     * Skips entries with empty or null image ids.
     *
     * @return array<string, string>
     */
    public function serviceImageIds(?string $project, ?string $workingDir): array
    {
        $result = [];

        foreach ($this->entries as $entry) {
            $matchProject = $project === null || $entry['compose_project'] === $project;
            $matchWorkingDir = $workingDir === null || $entry['compose_working_dir'] === $workingDir;

            if (! $matchProject || ! $matchWorkingDir) {
                continue;
            }

            $imageId = $entry['image_id'] ?? null;
            $service = $entry['compose_service'];

            if (is_string($imageId) && $imageId !== '' && $service !== null && $service !== '') {
                $result[$service] = $imageId;
            }
        }

        return $result;
    }
}
