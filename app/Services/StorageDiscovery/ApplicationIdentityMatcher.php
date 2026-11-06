<?php

namespace App\Services\StorageDiscovery;

use App\Models\Application;
use App\Models\Server;
use Illuminate\Database\Eloquent\Collection;

/**
 * Matches a discovered container to an existing Application using stable
 * Docker identity facts. Implements a six-rung ladder; the first rung with
 * any candidate wins. A container with `com.docker.compose.oneoff` set to
 * `True`/`true` skips matching entirely and creates a new row.
 *
 * Match order (first rung with any candidate wins):
 *   1. Non-empty `com.stratum.application` label matched against `identity_key`
 *   2. Compose project + service + container number
 *   3. Compose working_dir + service + container number
 *   4. First compose config file + service + container number
 *   5. Exact `container_name`
 *   6. Last resort: `slug` plus the sorted list of mount destinations,
 *      only when exactly one existing application matches
 */
class ApplicationIdentityMatcher
{
    /**
     * Match a discovered container to existing applications.
     *
     * @param  array<string, string>  $labels  Container labels from docker inspect
     * @param  array<int, array{type: string, name: string, source: string, destination: string}>  $mounts
     * @param  array<int>  $claimedApplicationIds  Application IDs already claimed in this discovery run
     * @return array{
     *     application: Application|null,
     *     candidates: Collection<int, Application>
     * }
     */
    public static function match(
        Server $server,
        array $labels,
        string $containerName,
        string $image,
        array $mounts,
        array $claimedApplicationIds = []
    ): array {
        // One-off compose containers skip matching entirely
        $oneoff = $labels['com.docker.compose.oneoff'] ?? null;
        if ($oneoff !== null && filter_var($oneoff, FILTER_VALIDATE_BOOLEAN)) {
            return [
                'application' => null,
                'candidates' => Collection::make(),
            ];
        }

        /** @var Collection<int, Application> $candidates */
        $candidates = Application::where('server_id', $server->getKey())
            ->whereNotIn('id', $claimedApplicationIds)
            ->whereNull('archived_at')
            ->get();

        // Rung 1: com.stratum.application label -> identity_key
        $identityKey = $labels['com.stratum.application'] ?? null;
        if ($identityKey !== null && $identityKey !== '') {
            $matches = $candidates->filter(
                fn (Application $app): bool => $app->identity_key === $identityKey
            )->values();

            if ($matches->isNotEmpty()) {
                return [
                    'application' => $matches->count() === 1 ? $matches->first() : null,
                    'candidates' => $matches,
                ];
            }
        }

        // Rung 2: compose project + service + container number
        $composeProject = $labels['com.docker.compose.project'] ?? null;
        $composeService = $labels['com.docker.compose.service'] ?? null;
        $composeContainerNumber = $labels['com.docker.compose.container-number'] ?? null;

        if ($composeProject !== null && $composeService !== null && $composeContainerNumber !== null) {
            $containerNumber = (int) $composeContainerNumber;
            $matches = $candidates->filter(
                fn (Application $app): bool => $app->compose_project === $composeProject
                    && $app->compose_service === $composeService
                    && $app->compose_container_number === $containerNumber
            )->values();

            if ($matches->isNotEmpty()) {
                return [
                    'application' => $matches->count() === 1 ? $matches->first() : null,
                    'candidates' => $matches,
                ];
            }
        }

        // Rung 3: compose working_dir + service + container number
        $composeWorkingDir = $labels['com.docker.compose.project.working_dir'] ?? null;
        if ($composeWorkingDir !== null && $composeService !== null && $composeContainerNumber !== null) {
            $containerNumber = (int) $composeContainerNumber;
            $matches = $candidates->filter(
                fn (Application $app): bool => $app->compose_working_dir === $composeWorkingDir
                    && $app->compose_service === $composeService
                    && $app->compose_container_number === $containerNumber
            )->values();

            if ($matches->isNotEmpty()) {
                return [
                    'application' => $matches->count() === 1 ? $matches->first() : null,
                    'candidates' => $matches,
                ];
            }
        }

        // Rung 4: first compose config file + service + container number
        $composeConfigFiles = $labels['com.docker.compose.project.config_files'] ?? null;
        if ($composeConfigFiles !== null && $composeService !== null && $composeContainerNumber !== null) {
            $configFiles = array_map('trim', explode(',', $composeConfigFiles));
            $firstConfigFile = $configFiles[0];

            if ($firstConfigFile !== '') {
                $containerNumber = (int) $composeContainerNumber;
                $matches = $candidates->filter(
                    fn (Application $app): bool => $app->compose_config_files !== null
                        && in_array($firstConfigFile, $app->compose_config_files, true)
                        && $app->compose_service === $composeService
                        && $app->compose_container_number === $containerNumber
                )->values();

                if ($matches->isNotEmpty()) {
                    return [
                        'application' => $matches->count() === 1 ? $matches->first() : null,
                        'candidates' => $matches,
                    ];
                }
            }
        }

        // Rung 5: exact container_name
        $matches = $candidates->filter(
            fn (Application $app): bool => $app->container_name === $containerName
        )->values();

        if ($matches->isNotEmpty()) {
            return [
                'application' => $matches->count() === 1 ? $matches->first() : null,
                'candidates' => $matches,
            ];
        }

        // Rung 6: slug + sorted mount destinations (only when exactly one matches)
        $slug = ContainerMountParser::imageSlug($image);
        $mountDestinations = self::normalizeMountDestinations($mounts);

        if ($mountDestinations !== []) {
            $matches = $candidates->filter(
                fn (Application $app): bool => $app->slug === $slug
            )->filter(function (Application $app) use ($mountDestinations) {
                return self::mountSetsMatch($mountDestinations, $app);
            })->values();

            if ($matches->count() === 1) {
                return [
                    'application' => $matches->first(),
                    'candidates' => $matches,
                ];
            }
        }

        return [
            'application' => null,
            'candidates' => Collection::make(),
        ];
    }

    /**
     * Find redeploy candidates for a container that had no identity match.
     *
     * Returns non-archived applications whose non-null `compose_project` and
     * `compose_working_dir` equal the container's labels and whose storage-item
     * `mount_path` set equals the sorted set of the container's mount destinations.
     *
     * @param  array<string, string>  $labels  Container labels from docker inspect
     * @param  array<int, array{type: string, name: string, source: string, destination: string}>  $mounts
     * @return Collection<int, Application>
     */
    public static function redeployCandidates(
        Server $server,
        array $labels,
        array $mounts,
        int $excludeApplicationId
    ): Collection {
        $composeProject = $labels['com.docker.compose.project'] ?? null;
        $composeWorkingDir = $labels['com.docker.compose.project.working_dir'] ?? null;

        if ($composeProject === null || $composeWorkingDir === null) {
            return Collection::make();
        }

        $mountDestinations = self::normalizeMountDestinations($mounts);

        if ($mountDestinations === []) {
            return Collection::make();
        }

        /** @var Collection<int, Application> $candidates */
        $candidates = Application::where('server_id', $server->getKey())
            ->whereNotIn('id', [$excludeApplicationId])
            ->whereNull('archived_at')
            ->where('compose_project', $composeProject)
            ->where('compose_working_dir', $composeWorkingDir)
            ->get();

        return $candidates->filter(
            fn (Application $app): bool => self::mountSetsMatch($mountDestinations, $app)
        )->values();
    }

    /**
     * Normalize a list of mount arrays to a sorted array of non-empty destinations.
     *
     * @param  array<int, array{type: string, name: string, source: string, destination: string}>  $mounts
     * @return array<int, string>
     */
    private static function normalizeMountDestinations(array $mounts): array
    {
        return collect($mounts)
            ->pluck('destination')
            ->filter()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Compare normalized mount destinations against an application's storage item mount paths.
     *
     * @param  array<int, string>  $mountDestinations  Already normalized (sorted, filtered)
     */
    private static function mountSetsMatch(array $mountDestinations, Application $app): bool
    {
        $existingMounts = $app->storageItems->pluck('mount_path')
            ->filter()
            ->sort()
            ->values()
            ->all();

        return $existingMounts === $mountDestinations;
    }
}
