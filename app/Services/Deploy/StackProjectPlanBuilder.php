<?php

namespace App\Services\Deploy;

use App\Data\Deploy\StackPlanIssue;
use App\Enums\MountType;
use App\Enums\StackPlanIssueKind;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Backup\DatabaseContainerDetector;
use App\Services\Shared\ComposeInputResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

/**
 * Shared service for building stack project plans from restored compose files.
 *
 * Extracted from DeploymentPlanner to enable reuse by verification and deploy paths.
 * Pure function — no I/O, no DB writes, no config reads.
 */
class StackProjectPlanBuilder
{
    public function __construct(
        private readonly ComposeInputResolver $composeInputResolver,
    ) {}

    /**
     * @param  string  $targetPath  The restore target path (from Restore::target_path)
     * @param  array<string, string>  $composeYaml  Map of absolute restored compose-file path => YAML contents
     * @param  list<string>  $projectComposePaths  Restored paths of this project's compose files (non-.env)
     * @param  string|null  $envSourcePath  Restored path of .env file if present
     * @param  list<Application>  $applications
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  list<array>  $manifestDbDumps
     * @param  bool  $includeDatabaseVolumes  Whether to include database service volumes (true for unlabelled projects)
     * @param  bool  $requireDatabaseDumps  Whether to require db_dumps for database entries (true for deploy, false for verification)
     * @param  array<int, string>  $excludedSourcePaths  Map of storage_item_id => provided source path for excluded mounts
     * @param  array<string, string>  $imageOverrides  Map of compose_service => image digest reference from backup manifest
     * @return array{
     *     project: string,
     *     working_dir: string,
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{source: string, destination: string}>,
     *     env: array{source: string, destination: string}|null,
     *     services: list<array{name: string, image: string, engine: string|null}>,
     *     binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     databases: list<array{
     *         service: string,
     *         engine: string,
     *         database: string,
     *         user: string,
     *         password: string,
     *         dump_source: string,
     *         dump_mount: string,
     *         volume_keys: list<string>,
     *         volume_declarations: array<string, array{external: bool, name?: string}>
     *     }>,
     *     error: string|null,
     *     issues: list<StackPlanIssue>,
     * }
     */
    public function build(
        string $targetPath,
        string $projectName,
        string $workingDir,
        string $slug,
        string $deployPath,
        string $composeDir,
        array $composeYaml,
        array $projectComposePaths,
        ?string $envSourcePath,
        array $applications,
        Collection $storageItems,
        array $manifestDbDumps,
        ?string $dumpProjectKey = null,
        bool $includeDatabaseVolumes = false,
        bool $requireDatabaseDumps = true,
        array $excludedSourcePaths = [],
        array $imageOverrides = [],
    ): array {
        $services = [];
        foreach ($applications as $app) {
            $serviceName = $app->metadata['labels']['com.docker.compose.service'] ?? '';
            $image = $imageOverrides[$serviceName] ?? (string) ($app->image ?? '');
            // Engine is always derived from the Application image, not the override
            $engine = $app->image !== '' ? DatabaseContainerDetector::engineFor((string) $app->image) : null;
            $services[] = [
                'name' => $serviceName,
                'image' => $image,
                'engine' => $engine,
            ];
        }

        // Build binds from StorageItems of project's applications
        $binds = $this->buildBinds($applications, $storageItems, $targetPath, $deployPath, $excludedSourcePaths);

        // Build volumes from StorageItems of project's applications
        $volumes = [];
        $volumeError = null;
        $issues = [];
        $orphanedVolumeIssues = [];
        try {
            $volumes = $this->buildVolumes($projectName, $applications, $storageItems, $targetPath, $deployPath, $composeYaml, $projectComposePaths, $includeDatabaseVolumes, $excludedSourcePaths, $orphanedVolumeIssues);
        } catch (StackPlanBuildException $e) {
            // Only treat as volume error if it's not an UndeclaredVolume (those are collected in $orphanedVolumeIssues)
            if ($e->issue->kind !== StackPlanIssueKind::UndeclaredVolume) {
                $volumeError = $e->getMessage();
                $volumes = [];
                $issues[] = $e->issue;
            }
        }
        // Merge orphaned volume issues into the main issues array
        $issues = array_merge($issues, $orphanedVolumeIssues);

        // Build databases from db_dumps
        $databases = [];
        $databaseError = null;
        try {
            $databases = $this->buildDatabases($projectName, $applications, $manifestDbDumps, $targetPath, $composeYaml, $projectComposePaths, $dumpProjectKey, $requireDatabaseDumps);
        } catch (StackPlanBuildException $e) {
            $databaseError = $e->getMessage();
            $databases = [];
            $issues[] = $e->issue;
        } catch (InvalidArgumentException $e) {
            $databaseError = $e->getMessage();
            $databases = [];
        }

        $error = $volumeError;
        if ($databaseError !== null) {
            $error = $error ? $error.'; '.$databaseError : $databaseError;
        }

        // Build files from projectComposePaths (non-.env files) using ComposeInputResolver
        $files = $this->composeInputResolver->files($composeDir, $projectComposePaths);

        // Build env from envSourcePath using ComposeInputResolver
        $env = $envSourcePath !== null ? $this->composeInputResolver->env($composeDir, $envSourcePath) : null;

        return [
            'project' => $projectName,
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
            'issues' => $issues,
        ];
    }

    /**
     * @param  list<Application>  $projectApps
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  array<int, string>  $excludedSourcePaths  Map of storage_item_id => provided source path
     * @return list<array{host_path: string, source: string, destination: string, move: bool}>
     *
     * @throws StackPlanBuildException
     */
    private function buildBinds(array $projectApps, Collection $storageItems, string $targetPath, string $deployPath, array $excludedSourcePaths = []): array
    {
        $bindMap = [];
        // Track excluded sources per host_path: host_path => provided source path
        $excludedSourcesByHostPath = [];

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

                // Check if this item has an excluded source path provided
                $excludedSourcePath = $excludedSourcePaths[$item->id] ?? null;

                if (! isset($bindMap[$hostPath])) {
                    if ($excludedSourcePath !== null) {
                        // Excluded bind with provided source path: source = destination = provided path, move = true
                        $bindMap[$hostPath] = [
                            'host_path' => $hostPath,
                            'source' => $excludedSourcePath,
                            'destination' => $excludedSourcePath,
                            'move' => true,
                            'has_data_dir_bind' => false,
                            'is_excluded' => true,
                        ];
                        $excludedSourcesByHostPath[$hostPath] = $excludedSourcePath;
                    } else {
                        $bindMap[$hostPath] = [
                            'host_path' => $hostPath,
                            'source' => $targetPath.$hostPath,
                            'destination' => $deployPath.'/data/'.ltrim($hostPath, '/'),
                            'move' => ! $isDataDirBind,
                            'has_data_dir_bind' => $isDataDirBind,
                            'is_excluded' => false,
                        ];
                    }
                } else {
                    // A bind for this host_path already exists in the map
                    $existing = &$bindMap[$hostPath];
                    $projectName = $projectApps[0]->compose_project ?? 'unknown';

                    // If the new item has an excluded source and the existing is not excluded,
                    // or vice versa, check for conflict
                    if ($excludedSourcePath !== null && ! $existing['is_excluded']) {
                        // New item is excluded with provided source, existing is included
                        $includedDestination = $existing['destination'];
                        if ($includedDestination !== $excludedSourcePath) {
                            throw new StackPlanBuildException(
                                new StackPlanIssue(
                                    kind: StackPlanIssueKind::AmbiguousExcludedSource,
                                    message: "excluded source path '{$excludedSourcePath}' for bind {$hostPath} conflicts with the included destination '{$includedDestination}' in project {$projectName}",
                                    project: $projectName,
                                    volumeName: null,
                                    service: null,
                                ),
                                "excluded source path '{$excludedSourcePath}' for bind {$hostPath} conflicts with the included destination '{$includedDestination}' in project {$projectName}"
                            );
                        }
                        // If destinations match, the excluded source is authoritative — update to it
                        $existing['source'] = $excludedSourcePath;
                        $existing['destination'] = $excludedSourcePath;
                        $existing['move'] = true;
                        $existing['has_data_dir_bind'] = false;
                        $existing['is_excluded'] = true;
                    } elseif ($excludedSourcePath === null && $existing['is_excluded']) {
                        // New item is included, existing is excluded with provided source
                        $excludedPath = $excludedSourcesByHostPath[$hostPath];
                        $includedDestination = $deployPath.'/data/'.ltrim($hostPath, '/');
                        if ($includedDestination !== $excludedPath) {
                            throw new StackPlanBuildException(
                                new StackPlanIssue(
                                    kind: StackPlanIssueKind::AmbiguousExcludedSource,
                                    message: "excluded source path '{$excludedPath}' for bind {$hostPath} conflicts with the included destination '{$includedDestination}' in project {$projectName}",
                                    project: $projectName,
                                    volumeName: null,
                                    service: null,
                                ),
                                "excluded source path '{$excludedPath}' for bind {$hostPath} conflicts with the included destination '{$includedDestination}' in project {$projectName}"
                            );
                        }
                        // If destinations match, keep the excluded source (already set)
                        // Ensure move=true
                        $existing['move'] = true;
                        $existing['has_data_dir_bind'] = false;
                    } else {
                        // Both are included or both are excluded (shouldn't happen for excluded)
                        // If any contributing bind is a data dir bind, the merged entry should have move=false
                        if ($isDataDirBind) {
                            $existing['move'] = false;
                            $existing['has_data_dir_bind'] = true;
                        }
                    }
                }
            }
        }

        // Convert to list and remove internal flags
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
     * @param  list<Application>  $projectApps
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths
     * @param  array<int, string>  $excludedSourcePaths  Map of storage_item_id => provided source path
     * @param  list<StackPlanIssue>  $orphanedVolumeIssues  Collected issues for orphaned volumes (passed by reference)
     * @return list<array{key: string, source: string, destination: string}>
     *
     * @throws StackPlanBuildException
     */
    private function buildVolumes(string $project, array $projectApps, Collection $storageItems, string $targetPath, string $deployPath, array $composeYaml, array $projectComposePaths, bool $includeDatabaseVolumes = false, array $excludedSourcePaths = [], array &$orphanedVolumeIssues = []): array
    {
        // First, parse only this project's compose YAML to get declared volumes
        /** @var array<string, array{external: bool, name?: string}> $declaredVolumes */
        $declaredVolumes = $this->parseDeclaredVolumes($composeYaml, $projectComposePaths);

        $volumeMap = [];
        // Track excluded sources per docker_volume_name: docker_volume_name => provided source path
        $excludedSourcesByVolumeName = [];

        foreach ($projectApps as $app) {
            // Skip database applications (engine not null) unless includeDatabaseVolumes is true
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
                    $message = "volume {$dockerVolumeName} is not declared in the compose files of project {$project}";
                    $orphanedVolumeIssues[] = new StackPlanIssue(
                        kind: StackPlanIssueKind::UndeclaredVolume,
                        message: $message,
                        project: $project,
                        volumeName: $dockerVolumeName,
                    );

                    continue;
                }

                $declaredVolume = $declaredVolumes[$key] ?? null;
                if ($declaredVolume !== null && $declaredVolume['external'] === true) {
                    $message = "volume {$dockerVolumeName} is external; deploy cannot remap it";
                    throw new StackPlanBuildException(
                        new StackPlanIssue(
                            kind: StackPlanIssueKind::ExternalVolume,
                            message: $message,
                            project: $project,
                            volumeName: $dockerVolumeName,
                        ),
                        $message
                    );
                }

                // Check if this item has an excluded source path provided
                $excludedSourcePath = $excludedSourcePaths[$item->id] ?? null;

                if (! isset($volumeMap[$dockerVolumeName])) {
                    if ($excludedSourcePath !== null) {
                        // Excluded volume with provided source path: source = destination = provided path
                        $volumeMap[$dockerVolumeName] = [
                            'key' => $key,
                            'source' => $excludedSourcePath,
                            'destination' => $excludedSourcePath,
                            'is_excluded' => true,
                        ];
                        $excludedSourcesByVolumeName[$dockerVolumeName] = $excludedSourcePath;
                    } else {
                        $sourcePath = $targetPath.'/var/lib/docker/volumes/'.$dockerVolumeName.'/_data';
                        $volumeMap[$dockerVolumeName] = [
                            'key' => $key,
                            'source' => $sourcePath,
                            'destination' => $deployPath.'/volumes/'.Str::slug($key),
                            'is_excluded' => false,
                        ];
                    }
                } else {
                    // A volume for this docker_volume_name already exists in the map
                    $existing = &$volumeMap[$dockerVolumeName];

                    // If the new item has an excluded source and the existing is not excluded,
                    // or vice versa, check for conflict
                    if ($excludedSourcePath !== null && ! $existing['is_excluded']) {
                        // New item is excluded with provided source, existing is included
                        $includedDestination = $existing['destination'];
                        if ($includedDestination !== $excludedSourcePath) {
                            throw new StackPlanBuildException(
                                new StackPlanIssue(
                                    kind: StackPlanIssueKind::AmbiguousExcludedSource,
                                    message: "excluded source path '{$excludedSourcePath}' for volume {$dockerVolumeName} conflicts with the included destination '{$includedDestination}' in project {$project}",
                                    project: $project,
                                    volumeName: $dockerVolumeName,
                                    service: null,
                                ),
                                "excluded source path '{$excludedSourcePath}' for volume {$dockerVolumeName} conflicts with the included destination '{$includedDestination}' in project {$project}"
                            );
                        }
                        // If destinations match, the excluded source is authoritative — keep it
                        // Source/destination already set to excluded path
                    } elseif ($excludedSourcePath === null && $existing['is_excluded']) {
                        // New item is included, existing is excluded with provided source
                        $excludedPath = $excludedSourcesByVolumeName[$dockerVolumeName];
                        $includedDestination = $deployPath.'/volumes/'.Str::slug($key);
                        if ($includedDestination !== $excludedPath) {
                            throw new StackPlanBuildException(
                                new StackPlanIssue(
                                    kind: StackPlanIssueKind::AmbiguousExcludedSource,
                                    message: "excluded source path '{$excludedPath}' for volume {$dockerVolumeName} conflicts with the included destination '{$includedDestination}' in project {$project}",
                                    project: $project,
                                    volumeName: $dockerVolumeName,
                                    service: null,
                                ),
                                "excluded source path '{$excludedPath}' for volume {$dockerVolumeName} conflicts with the included destination '{$includedDestination}' in project {$project}"
                            );
                        }
                        // If destinations match, keep the excluded source (already set)
                    }
                    // If both are included or both excluded, keep the first (no conflict possible for same key)
                }
            }
        }

        // Convert to list and remove internal flag
        $result = [];
        foreach ($volumeMap as $volume) {
            $result[] = [
                'key' => $volume['key'],
                'source' => $volume['source'],
                'destination' => $volume['destination'],
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths
     * @return array<string, array{external: bool, name?: string}>
     */
    private function parseDeclaredVolumes(array $composeYaml, array $projectComposePaths): array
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
            $documents = ComposeInputResolver::documents($yaml);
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
     * @param  list<Application>  $projectApps
     * @param  array<string, string>  $composeYaml
     * @param  list<string>  $projectComposePaths
     * @param  bool  $requireDatabaseDumps  Whether to require db_dumps (true for deploy, false for verification)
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
    private function buildDatabases(string $project, array $projectApps, array $manifestDbDumps, string $targetPath, array $composeYaml, array $projectComposePaths, ?string $dumpProjectKey = null, bool $requireDatabaseDumps = true): array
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
                if ($requireDatabaseDumps) {
                    $message = "no completed database dump for service {$serviceName} in project {$project}";
                    throw new StackPlanBuildException(
                        new StackPlanIssue(
                            kind: StackPlanIssueKind::MissingDump,
                            message: $message,
                            project: $project,
                            service: $serviceName,
                        ),
                        $message
                    );
                }
                // For verification without dumps, still build entry but with empty dump_source
                $dumpSource = '';
            } else {
                $dumpSource = $this->composeInputResolver->restoredPath($targetPath, $dump['dump_path']);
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
                $message = "cannot derive database credentials for service {$serviceName} in project {$project}";
                throw new StackPlanBuildException(
                    new StackPlanIssue(
                        kind: StackPlanIssueKind::CredentialDerivation,
                        message: $message,
                        project: $project,
                        service: $serviceName,
                    ),
                    $message
                );
            }

            $volumeKeys = $this->getDatabaseServiceVolumeKeys($project, $serviceName, $composeYaml, $projectComposePaths);
            $declaredVolumes = $this->parseDeclaredVolumes($composeYaml, $projectComposePaths);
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
                'dump_source' => $dumpSource,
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
            $documents = ComposeInputResolver::documents($yaml);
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
