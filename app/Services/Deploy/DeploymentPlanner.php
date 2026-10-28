<?php

namespace App\Services\Deploy;

use App\Enums\MountType;
use App\Models\Application;
use App\Models\Restore;
use App\Models\StorageItem;
use App\Services\Backup\DatabaseContainerDetector;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Exception thrown when two projects in a single deployment plan would have colliding slugs.
 */
class DeploymentSlugCollisionException extends InvalidArgumentException {}

/**
 * Builds a deploy plan from a completed restore.
 * Pure function — no I/O, no DB writes, no config reads.
 */
class DeploymentPlanner
{
    /**
     * @param  array<string, string>  $composeYaml  Map of absolute restored compose-file path => YAML contents
     * @return array{
     *     deploy_root: string,
     *     projects: list<array{
     *         project: string,
     *         working_dir: string,
     *         slug: string,
     *         deploy_path: string,
     *         compose_dir: string,
     *         files: list<array{source: string, destination: string}>,
     *         env: array{source: string, destination: string}|null,
     *         services: list<array{name: string, image: string, engine: string|null}>,
     *         binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *         volumes: list<array{key: string, source: string, destination: string}>,
     *         databases: list<array{
     *             service: string,
     *             engine: string,
     *             database: string,
     *             user: string,
     *             password: string,
     *             dump_source: string,
     *             dump_mount: string,
     *             volume_keys: list<string>,
     *             volume_declarations: array<string, array{external: bool, name?: string}>
     *         }>,
     *         error: string|null,
     *     }>
     * }
     */
    public function build(Restore $restore, string $deployRoot, array $composeYaml): array
    {
        $targetPath = $restore->target_path;
        if ($targetPath === null || $targetPath === '') {
            throw new InvalidArgumentException('restore has no target path');
        }

        $targetPath = rtrim($targetPath, '/');
        $targetServerId = $restore->target_server_id ?? $restore->server_id;
        $backup = $restore->backup;
        $sourceServer = $backup->server;

        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];

        // Get all applications for the source server, grouped by compose_project
        /** @var Collection<int, Application> $allApplications */
        $allApplications = Application::where('server_id', $sourceServer->id)->get();
        $applications = $allApplications->groupBy('compose_project');
        $nullComposeApplications = $allApplications->filter(fn ($a) => $a->compose_project === null);

        // Get all storage items for the source server, grouped by application
        /** @var Collection<int, Collection<int, StorageItem>> $storageItems */
        $storageItems = StorageItem::where('server_id', $sourceServer->id)
            ->whereNotNull('application_id')
            ->get()
            ->groupBy('application_id');

        $deployRoot = rtrim($deployRoot, '/');
        $projects = [];

        // Track slugs within this plan to detect collisions
        $slugsInPlan = [];

        foreach ($manifestComposeFiles as $index => $entry) {
            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }

            $rawProject = $entry['project'] ?? null;
            $workingDir = $entry['working_dir'] ?? '';
            $manifestPaths = $entry['files'] ?? [];

            // Skip entries with neither files nor .env
            $hasFiles = false;
            $hasEnv = false;
            foreach ($manifestPaths as $path) {
                $base = basename((string) $path);
                if ($base === '.env') {
                    $hasEnv = true;
                } else {
                    $hasFiles = true;
                }
            }
            if (! $hasFiles && ! $hasEnv) {
                continue;
            }

            // Determine project name for slug: use raw project if available and not 'unknown', otherwise derive stable unique key
            // from manifest entry (working_dir + index) to avoid all 'unknown' entries colliding
            $isExplicitUnknownLabelled = ($rawProject === 'unknown' && $applications->has('unknown'));

            if ($rawProject !== null && $rawProject !== '' && $rawProject !== 'unknown') {
                $project = $rawProject;
            } elseif ($isExplicitUnknownLabelled) {
                $project = 'unknown';
            } else {
                // Derive stable unique key from working_dir and index
                $baseName = $workingDir !== '' ? basename($workingDir) : 'project';
                $project = $baseName.'-'.($index + 1);
            }

            $restoreId = $restore->id;

            // Build slug: stratum-<targetServerId>-<restoreId>-<project-slug>
            $slug = 'stratum-'.$targetServerId.'-'.$restoreId.'-'.Str::slug($project);

            // Check for slug collision within this plan
            if (isset($slugsInPlan[$slug])) {
                // Two different manifest entries would produce the same slug
                throw new DeploymentSlugCollisionException(
                    "slug collision in deployment plan: projects '{$slugsInPlan[$slug]}' and '{$project}' both slug to '{$slug}'"
                );
            }
            $slugsInPlan[$slug] = $project;

            $deployPath = $deployRoot.'/'.$slug;
            $composeDir = $deployPath.'/compose';

            $files = [];
            $env = null;

            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $base = basename($manifestPath);
                $restoredPath = $targetPath.'/'.ltrim($manifestPath, '/');

                if (! isset($composeYaml[$restoredPath])) {
                    continue;
                }

                if ($base === '.env') {
                    if ($env === null) {
                        $env = [
                            'source' => $restoredPath,
                            'destination' => $composeDir.'/.env',
                        ];
                    }
                } else {
                    $files[] = [
                        'source' => $restoredPath,
                        'destination' => $composeDir.'/'.$base,
                    ];
                }
            }

            if ($files === [] && $env === null) {
                continue;
            }

            // Collect restored paths for this project's compose files (non-.env files)
            $projectComposePaths = array_column($files, 'source');

            $isUnlabelled = ($rawProject === null || $rawProject === '' || $rawProject === 'unknown');

            // Resolve the Applications backing this manifest entry
            $resolutionError = null;
            $dumpProjectKey = $rawProject === null || $rawProject === '' ? 'unknown' : (string) $rawProject;

            if ($isUnlabelled) {
                // Explicitly labelled 'unknown' projects keep their rows when present
                if ($rawProject === 'unknown' && $applications->has('unknown')) {
                    $projectApps = $applications->get('unknown', collect());
                    $dumpProjectKey = 'unknown';
                } else {
                    // Resolve null-compose_project Applications by working_dir label
                    $matched = $nullComposeApplications->filter(function ($app) use ($workingDir) {
                        $label = $app->metadata['labels']['com.docker.compose.project.working_dir'] ?? null;

                        return $label === $workingDir;
                    })->values();

                    if ($matched->count() !== 1) {
                        $projectApps = collect();
                        $resolutionError = "could not resolve applications for entry {$workingDir}";
                    } else {
                        $projectApps = $matched;
                        $dumpProjectKey = 'unknown';
                    }
                }
            } else {
                $projectApps = $applications->get($rawProject, collect());
                $dumpProjectKey = (string) $rawProject;
            }
            $services = [];
            foreach ($projectApps as $app) {
                $serviceName = $app->metadata['labels']['com.docker.compose.service'] ?? '';
                $image = (string) ($app->image ?? '');
                $engine = $image !== '' ? DatabaseContainerDetector::engineFor($image) : null;
                $services[] = [
                    'name' => $serviceName,
                    'image' => $image,
                    'engine' => $engine,
                ];
            }

            // Build binds from StorageItems of project's applications
            $binds = $this->buildBinds($project, $projectApps, $storageItems, $targetPath, $deployPath);

            // Build volumes from StorageItems of project's applications
            $volumes = [];
            $volumeError = null;
            try {
                $volumes = $this->buildVolumes($project, $projectApps, $storageItems, $targetPath, $deployPath, $composeYaml, $projectComposePaths, $isUnlabelled);
            } catch (InvalidArgumentException $e) {
                $volumeError = $e->getMessage();
                $volumes = [];
            }

            // Build databases from db_dumps
            $databases = [];
            $databaseError = null;
            try {
                $databases = $this->buildDatabases($project, $projectApps, $manifestDbDumps, $targetPath, $composeYaml, $projectComposePaths, $dumpProjectKey);
            } catch (InvalidArgumentException $e) {
                $databaseError = $e->getMessage();
                $databases = [];
            }

            $error = $resolutionError;
            if ($volumeError !== null) {
                $error = $error ? $error.'; '.$volumeError : $volumeError;
            }
            if ($databaseError !== null) {
                $error = $error ? $error.'; '.$databaseError : $databaseError;
            }

            $projects[] = [
                'project' => $project,
                'working_dir' => $workingDir,
                'slug' => $slug,
                'deploy_path' => $deployPath,
                'compose_dir' => $composeDir,
                'files' => $files,
                'env' => $env,
                'services' => $services,
                'binds' => $binds,
                'volumes' => $volumes,
                'databases' => $databases,
                'error' => $error,
            ];
        }

        return [
            'deploy_root' => $deployRoot,
            'projects' => $projects,
        ];
    }

    /**
     * @param  Collection<int, Application>  $projectApps
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @return list<array{host_path: string, source: string, destination: string, move: bool}>
     */
    private function buildBinds(string $project, Collection $projectApps, Collection $storageItems, string $targetPath, string $deployPath): array
    {
        $bindMap = [];

        foreach ($projectApps as $app) {
            /** @var Collection<int, StorageItem> $appStorageItems */
            $appStorageItems = $storageItems->get($app->id, collect());
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }

            // Parse runtime_env for data directory lookup
            $runtimeEnv = $this->parseRuntimeEnv($app->runtime_env ?? []);

            // Determine data directory for this engine
            $dataDir = null;
            if ($engine !== null) {
                $dataDir = $this->getDataDirectory($engine, $runtimeEnv);
            }

            foreach ($appStorageItems as $item) {
                if ($item->mount_type !== MountType::BIND) {
                    continue;
                }
                if ($item->host_path === null || $item->host_path === '') {
                    continue;
                }

                $hostPath = $item->host_path;
                $mountPath = $item->mount_path;

                // Determine if this bind is a database data directory
                $isDataDirBind = false;
                if ($engine !== null && $dataDir !== null) {
                    // Check if mount_path is the same as, under, or a parent of the data directory
                    $isDataDirBind = $this->isPathRelatedToDataDir($mountPath, $dataDir);
                }

                if (! isset($bindMap[$hostPath])) {
                    $bindMap[$hostPath] = [
                        'host_path' => $hostPath,
                        'source' => $targetPath.$hostPath,
                        'destination' => $deployPath.'/data/'.ltrim($hostPath, '/'),
                        'move' => ! $isDataDirBind,
                        'has_data_dir_bind' => $isDataDirBind,
                    ];
                } else {
                    // If any contributing bind is a data dir bind, the merged entry should have move=false
                    if ($isDataDirBind) {
                        $bindMap[$hostPath]['move'] = false;
                        $bindMap[$hostPath]['has_data_dir_bind'] = true;
                    }
                }
            }
        }

        // Convert to list and remove internal flag
        $result = [];
        foreach ($bindMap as $bind) {
            $result[] = [
                'host_path' => $bind['host_path'],
                'source' => $bind['source'],
                'destination' => $bind['destination'],
                'move' => $bind['move'],
            ];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Application>  $projectApps
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths  Restored paths of this project's compose files
     * @return list<array{key: string, source: string, destination: string}>
     */
    private function buildVolumes(string $project, Collection $projectApps, Collection $storageItems, string $targetPath, string $deployPath, array $composeYaml, array $projectComposePaths, bool $includeDatabaseVolumes = false): array
    {
        // First, parse only this project's compose YAML to get declared volumes
        /** @var array<string, array{external: bool, name?: string}> $declaredVolumes */
        $declaredVolumes = $this->parseDeclaredVolumes($project, $composeYaml, $targetPath, $projectComposePaths);

        $volumeMap = [];

        foreach ($projectApps as $app) {
            // Skip database applications (engine not null)
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }
            if ($engine !== null && ! $includeDatabaseVolumes) {
                continue;
            }

            /** @var Collection<int, StorageItem> $appStorageItems */
            $appStorageItems = $storageItems->get($app->id, collect());

            foreach ($appStorageItems as $item) {
                if ($item->mount_type !== MountType::VOLUME) {
                    continue;
                }
                if ($item->docker_volume_name === null || $item->docker_volume_name === '') {
                    continue;
                }

                $dockerVolumeName = $item->docker_volume_name;
                $key = $this->resolveVolumeKey($dockerVolumeName, $project, $declaredVolumes);

                if ($key === null) {
                    throw new InvalidArgumentException("volume {$dockerVolumeName} is not declared in the compose files of project {$project}");
                }

                $declaredVolume = $declaredVolumes[$key] ?? null;
                if ($declaredVolume !== null && $declaredVolume['external'] === true) {
                    throw new InvalidArgumentException("volume {$dockerVolumeName} is external; deploy cannot remap it");
                }

                if (! isset($volumeMap[$dockerVolumeName])) {
                    $sourcePath = $targetPath.'/var/lib/docker/volumes/'.$dockerVolumeName.'/_data';
                    $volumeMap[$dockerVolumeName] = [
                        'key' => $key,
                        'source' => $sourcePath,
                        'destination' => $deployPath.'/volumes/'.Str::slug($key),
                    ];
                }
            }
        }

        return array_values($volumeMap);
    }

    /**
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths  Restored paths of this project's compose files
     * @return array<string, array{external: bool, name?: string}>
     */
    private function parseDeclaredVolumes(string $project, array $composeYaml, string $targetPath, array $projectComposePaths): array
    {
        /** @var array<string, array{external: bool, name?: string}> $volumes */
        $volumes = [];

        // Only process compose files belonging to this project
        foreach ($projectComposePaths as $path) {
            if (! isset($composeYaml[$path])) {
                continue;
            }
            $yaml = $composeYaml[$path];

            // Split multi-document YAML
            $documents = preg_split('/\n---\n/', $yaml);
            if ($documents === false) {
                continue;
            }
            foreach ($documents as $doc) {
                $doc = trim($doc);
                if ($doc === '') {
                    continue;
                }

                try {
                    $parsed = Yaml::parse($doc);
                } catch (\Throwable) {
                    continue;
                }
                if (! is_array($parsed)) {
                    continue;
                }

                // Handle volumes at top level
                if (isset($parsed['volumes']) && is_array($parsed['volumes'])) {
                    foreach ($parsed['volumes'] as $key => $config) {
                        // Initialize if not exists
                        if (! isset($volumes[$key])) {
                            $volumes[$key] = [
                                'external' => false,
                            ];
                        }
                        // Merge: preserve external=true and name from ANY document
                        if (is_array($config)) {
                            if (isset($config['external']) && $config['external'] === true) {
                                $volumes[$key]['external'] = true;
                            }
                            if (isset($config['name']) && is_string($config['name'])) {
                                // Track named volumes - keep the first name found (or any, they should be consistent)
                                $volumes[$key]['name'] = $config['name'];
                            }
                        }
                    }
                }
            }
        }

        return $volumes;
    }

    /**
     * @param  array<string, array{external: bool, name?: string}>  $declaredVolumes
     */
    private function resolveVolumeKey(string $dockerVolumeName, string $project, array $declaredVolumes): ?string
    {
        // Direct match: docker_volume_name === key
        if (isset($declaredVolumes[$dockerVolumeName])) {
            return $dockerVolumeName;
        }

        // Prefix match: docker_volume_name === project_key
        $prefix = $project.'_';
        if (str_starts_with($dockerVolumeName, $prefix)) {
            $key = substr($dockerVolumeName, strlen($prefix));
            if (isset($declaredVolumes[$key])) {
                return $key;
            }
        }

        // Name match: declared volume has name: <docker_volume_name>
        foreach ($declaredVolumes as $key => $config) {
            if (isset($config['name']) && $config['name'] === $dockerVolumeName) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  list<array>  $manifestDbDumps
     * @param  Collection<int, Application>  $projectApps
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths
     * @return list<array{
     *     service: string,
     *     engine: string,
     *     database: string,
     *     user: string,
     *     password: string,
     *     dump_source: string,
     *     dump_mount: string,
     *     volume_keys: list<string>,
     *     volume_declarations: array<string, array{external: bool, name?: string}>
     * }>
     */
    private function buildDatabases(string $project, Collection $projectApps, array $manifestDbDumps, string $targetPath, array $composeYaml, array $projectComposePaths, ?string $dumpProjectKey = null): array
    {
        $databases = [];

        foreach ($projectApps as $app) {
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }
            if ($engine === null) {
                continue;
            }

            $serviceName = $app->metadata['labels']['com.docker.compose.service'] ?? '';
            $containerName = $app->container_name ?? '';

            // Find matching db_dump
            $dump = null;
            $matchKey = $dumpProjectKey ?? $project;
            foreach ($manifestDbDumps as $dbDump) {
                $dumpProject = $dbDump['compose_project'] ?? '';
                $projectMatches = ($dumpProject === $matchKey)
                    || ($matchKey === 'unknown' && in_array($dumpProject, ['unknown', null, ''], true));
                if (! $projectMatches) {
                    continue;
                }
                if (($dbDump['service'] ?? '') !== $serviceName && ($dbDump['container_name'] ?? '') !== $containerName) {
                    continue;
                }
                if (($dbDump['status'] ?? '') !== 'ok') {
                    continue;
                }
                $dump = $dbDump;
                break;
            }

            if ($dump === null) {
                throw new InvalidArgumentException("no completed database dump for service {$serviceName} in project {$project}");
            }

            // Build detected-db array for deriveCredentials
            // Parse runtime_env from ['KEY=VALUE', ...] to associative array
            $runtimeEnv = $this->parseRuntimeEnv($app->runtime_env ?? []);

            $detectedDb = [
                'container_name' => $containerName,
                'container_id' => '',
                'slug' => $app->slug,
                'engine' => $engine,
                'image_base' => $engine,
                'env' => $runtimeEnv,
                'network_mode' => null,
            ];

            $credentials = DatabaseContainerDetector::deriveCredentials($detectedDb);
            if ($credentials === null) {
                throw new InvalidArgumentException("cannot derive database credentials for service {$serviceName} in project {$project}");
            }

            $volumeKeys = $this->getDatabaseServiceVolumeKeys($project, $serviceName, $composeYaml, $projectComposePaths);
            $declaredVolumes = $this->parseDeclaredVolumes($project, $composeYaml, $targetPath, $projectComposePaths);
            $volumeDeclarations = [];
            foreach ($volumeKeys as $key) {
                $volumeDeclarations[$key] = $declaredVolumes[$key] ?? ['external' => false];
            }

            $databases[] = [
                'service' => $serviceName,
                'engine' => $engine,
                'database' => $credentials['database'],
                'user' => $credentials['user'],
                'password' => $credentials['password'],
                'dump_source' => $targetPath.'/'.ltrim($dump['dump_path'], '/'),
                'dump_mount' => '/stratum-dumps',
                'volume_keys' => $volumeKeys,
                'volume_declarations' => $volumeDeclarations,
            ];
        }

        return $databases;
    }

    /**
     * Get the volume keys used by a database service from the compose files.
     *
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths
     * @return list<string> Volume keys (as declared in the compose file's volumes section)
     */
    private function getDatabaseServiceVolumeKeys(string $project, string $serviceName, array $composeYaml, array $projectComposePaths): array
    {
        $volumeKeys = [];

        foreach ($projectComposePaths as $path) {
            if (! isset($composeYaml[$path])) {
                continue;
            }
            $yaml = $composeYaml[$path];

            // Split multi-document YAML
            $documents = preg_split('/\n---\n/', $yaml);
            if ($documents === false) {
                continue;
            }
            foreach ($documents as $doc) {
                $doc = trim($doc);
                if ($doc === '') {
                    continue;
                }

                try {
                    $parsed = Yaml::parse($doc);
                } catch (\Throwable) {
                    continue;
                }
                if (! is_array($parsed)) {
                    continue;
                }

                // Find the service and its volumes
                if (isset($parsed['services']) && is_array($parsed['services'])) {
                    foreach ($parsed['services'] as $svcName => $svcConfig) {
                        if ($svcName !== $serviceName) {
                            continue;
                        }
                        if (! isset($svcConfig['volumes']) || ! is_array($svcConfig['volumes'])) {
                            continue;
                        }
                        foreach ($svcConfig['volumes'] as $volumeSpec) {
                            // Volume spec can be "key:path" or just "key" (short syntax)
                            // We need to extract the key (left side before colon if present)
                            if (is_string($volumeSpec)) {
                                $parts = explode(':', $volumeSpec, 2);
                                $key = $parts[0];
                                $volumeKeys[] = $key;
                            } elseif (is_array($volumeSpec) && isset($volumeSpec['source'])) {
                                // Long syntax: {source: 'key', target: 'path', ...}
                                $volumeKeys[] = $volumeSpec['source'];
                            }
                        }
                    }
                }
            }
        }

        return array_values(array_unique($volumeKeys));
    }

    /**
     * @param  array<string, string>|string|null  $runtimeEnv
     * @return array<string, string>
     */
    private function parseRuntimeEnv($runtimeEnv): array
    {
        $result = [];
        if (! is_array($runtimeEnv)) {
            return $result;
        }
        /** @var list<string> $runtimeEnv */
        foreach ($runtimeEnv as $entry) {
            if (str_contains($entry, '=')) {
                [$key, $value] = explode('=', $entry, 2);
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $runtimeEnv
     */
    private function getDataDirectory(string $engine, array $runtimeEnv): ?string
    {
        return match ($engine) {
            'postgres' => ! empty($runtimeEnv['PGDATA'] ?? '') ? $runtimeEnv['PGDATA'] : '/var/lib/postgresql/data',
            'mysql', 'mariadb' => '/var/lib/mysql',
            default => null,
        };
    }

    private function isPathRelatedToDataDir(string $mountPath, string $dataDir): bool
    {
        $mountPath = rtrim($mountPath, '/');
        $dataDir = rtrim($dataDir, '/');

        // Same path
        if ($mountPath === $dataDir) {
            return true;
        }

        // mount_path is under data_dir
        if (str_starts_with($mountPath, $dataDir.'/')) {
            return true;
        }

        // mount_path is a parent of data_dir
        if (str_starts_with($dataDir, $mountPath.'/')) {
            return true;
        }

        return false;
    }
}
