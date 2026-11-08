<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Backup\DatabaseContainerDetector;
use App\Support\ShellQuote;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds the inputs for StackVerificationProjectBuilder from a restored stack backup.
 *
 * This extracts the project-building logic from DeploymentPlanner and adapts it
 * for the verification context (same-host scratch restore, no Restore row).
 */
class StackVerificationProjectInputs
{
    public function __construct(
        private readonly ServerExecutor $executor,
    ) {}

    /**
     * Build all inputs needed by StackVerificationProjectBuilder::build().
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @return array{
     *     composeYaml: array<string, string>,
     *     bindMap: array<string, string>,
     *     images: array<string, string>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     envPath: string|null,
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
     *     projectName: string,
     *     workingDir: string,
     * }
     *
     * @throws RuntimeException When compose files cannot be read or parsed.
     */
    public function build(
        Server $source,
        Backup $backup,
        string $restoredRoot,
        int $runId,
        Collection $subjectApplications,
    ): array {
        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];

        // 1. Read restored compose files into a map (absolute restored path => YAML contents)
        $composeYaml = $this->readRestoredComposeFiles($source, $restoredRoot, $manifestComposeFiles);

        // 2. Determine project name and working_dir from the first valid compose entry
        $projectName = $this->resolveProjectName($subjectApplications, $manifestComposeFiles);
        $workingDir = $this->resolveWorkingDir($subjectApplications, $manifestComposeFiles);

        // 3. Get all storage items for the subject applications
        $applicationIds = $subjectApplications->pluck('id')->all();
        /** @var Collection<int, Collection<int, StorageItem>> $storageItems */
        $storageItems = StorageItem::whereIn('application_id', $applicationIds)
            ->whereNotNull('host_path')
            ->get()
            ->groupBy('application_id');

        // 4. Build bind map from bind mounts (host_path => restored scratch path)
        $bindMap = $this->buildBindMap($subjectApplications, $storageItems, $restoredRoot);

        // 5. Build images map (compose_service => image)
        $images = [];
        foreach ($subjectApplications as $app) {
            $service = $app->compose_service ?? '';
            if ($service !== '' && $app->image !== null) {
                $images[$service] = $app->image;
            }
        }

        // 6. Build volumes from docker_volume_name storage items
        $volumes = $this->buildVolumes($subjectApplications, $storageItems, $restoredRoot, $composeYaml, $manifestComposeFiles, $projectName);

        // 7. Find .env path
        $envPath = $this->findEnvPath($manifestComposeFiles, $restoredRoot);

        // 8. Build databases from db_dumps
        $databases = $this->buildDatabases(
            $subjectApplications,
            $storageItems,
            $manifestDbDumps,
            $restoredRoot,
            $composeYaml,
            $manifestComposeFiles,
        );

        return [
            'composeYaml' => $composeYaml,
            'bindMap' => $bindMap,
            'images' => $images,
            'volumes' => $volumes,
            'envPath' => $envPath,
            'databases' => $databases,
            'projectName' => $projectName,
            'workingDir' => $workingDir,
        ];
    }

    /**
     * Read restored compose files from the remote host.
     *
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     * @return array<string, string> absolute restored path => YAML contents
     */
    private function readRestoredComposeFiles(Server $server, string $restoredRoot, array $manifestComposeFiles): array
    {
        $composeYaml = [];

        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'];
            if ($status === 'failed') {
                continue;
            }

            $manifestPaths = $entry['files'];

            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $base = basename($manifestPath);
                $restoredPath = $restoredRoot.'/'.ltrim($manifestPath, '/');

                // Skip if already read
                if (isset($composeYaml[$restoredPath])) {
                    continue;
                }

                // Read the file from the remote host
                $result = $this->executor->execute($server, 'cat '.ShellQuote::quote($restoredPath).' 2>/dev/null || true');
                if ($result->failed() || trim($result->stdout) === '') {
                    // File might not exist (e.g., .env is optional)
                    continue;
                }

                $composeYaml[$restoredPath] = $result->stdout;
            }
        }

        return $composeYaml;
    }

    /**
     * Resolve project name from subject applications or manifest.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     */
    private function resolveProjectName(Collection $subjectApplications, array $manifestComposeFiles): string
    {
        foreach ($subjectApplications as $application) {
            if ($application->compose_project !== null && $application->compose_project !== '') {
                return $application->compose_project;
            }
        }

        // Fallback to first manifest entry's project
        foreach ($manifestComposeFiles as $entry) {
            $project = $entry['project'] ?? null;
            if ($project !== null && $project !== '' && $project !== 'unknown') {
                return $project;
            }
        }

        return 'project';
    }

    /**
     * Resolve working directory from subject applications or manifest.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     */
    private function resolveWorkingDir(Collection $subjectApplications, array $manifestComposeFiles): string
    {
        foreach ($subjectApplications as $application) {
            if ($application->compose_working_dir !== null && $application->compose_working_dir !== '') {
                return $application->compose_working_dir;
            }
        }

        foreach ($manifestComposeFiles as $entry) {
            $workingDir = $entry['working_dir'] ?? '';
            if ($workingDir !== '') {
                return $workingDir;
            }
        }

        return '';
    }

    /**
     * Build bind map from bind mount storage items.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @return array<string, string> host_path => restored scratch path
     */
    private function buildBindMap(Collection $subjectApplications, Collection $storageItems, string $restoredRoot): array
    {
        $bindMap = [];

        foreach ($subjectApplications as $app) {
            /** @var Collection<int, StorageItem> $appStorageItems */
            $appStorageItems = $storageItems->get($app->id, collect());
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }

            $runtimeEnv = $this->parseRuntimeEnv($app->runtime_env ?? []);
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
                    $isDataDirBind = $this->isPathRelatedToDataDir($mountPath, $dataDir);
                }

                if (! isset($bindMap[$hostPath])) {
                    $bindMap[$hostPath] = $restoredRoot.$hostPath;
                }
            }
        }

        return $bindMap;
    }

    /**
     * Build volumes from docker volume storage items.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  array<string, string>  $composeYaml
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     * @return list<array{key: string, source: string, destination: string}>
     */
    private function buildVolumes(
        Collection $subjectApplications,
        Collection $storageItems,
        string $restoredRoot,
        array $composeYaml,
        array $manifestComposeFiles,
        string $projectName,
    ): array {
        // Parse declared volumes from compose files
        $declaredVolumes = $this->parseDeclaredVolumes($composeYaml, $manifestComposeFiles, $restoredRoot);

        $volumeMap = [];

        foreach ($subjectApplications as $app) {
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }
            // Include database volumes in verification (they're needed for DB boot)
            // The deploy planner skips them when includeDatabaseVolumes=false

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
                $key = $this->resolveVolumeKey($dockerVolumeName, $projectName, $declaredVolumes);

                if ($key === null) {
                    throw new InvalidArgumentException("volume {$dockerVolumeName} is not declared in the compose files");
                }

                $declaredVolume = $declaredVolumes[$key] ?? null;
                if ($declaredVolume !== null && $declaredVolume['external'] === true) {
                    throw new InvalidArgumentException("volume {$dockerVolumeName} is external; verification cannot remap it");
                }

                if (! isset($volumeMap[$dockerVolumeName])) {
                    $sourcePath = $restoredRoot.'/var/lib/docker/volumes/'.$dockerVolumeName.'/_data';
                    $volumeMap[$dockerVolumeName] = [
                        'key' => $key,
                        'source' => $sourcePath,
                        'destination' => $restoredRoot.'/verification/volumes/'.$key,
                    ];
                }
            }
        }

        return array_values($volumeMap);
    }

    /**
     * Parse declared volumes from compose YAML.
     *
     * @param  array<string, string>  $composeYaml
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     * @return array<string, array{external: bool, name?: string}>
     */
    private function parseDeclaredVolumes(
        array $composeYaml,
        array $manifestComposeFiles,
        string $restoredRoot,
    ): array {
        $volumes = [];

        // Build list of restored compose file paths for this project
        $projectComposePaths = [];
        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'];
            if ($status === 'failed') {
                continue;
            }

            foreach ($entry['files'] as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $base = basename($manifestPath);
                if ($base === '.env') {
                    continue;
                }
                $restoredPath = $restoredRoot.'/'.ltrim($manifestPath, '/');
                if (isset($composeYaml[$restoredPath])) {
                    $projectComposePaths[] = $restoredPath;
                }
            }
        }

        foreach ($projectComposePaths as $path) {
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

                if (isset($parsed['volumes']) && is_array($parsed['volumes'])) {
                    foreach ($parsed['volumes'] as $key => $config) {
                        if (! isset($volumes[$key])) {
                            $volumes[$key] = ['external' => false];
                        }
                        if (is_array($config)) {
                            if (isset($config['external']) && $config['external'] === true) {
                                $volumes[$key]['external'] = true;
                            }
                            if (isset($config['name']) && is_string($config['name'])) {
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
     * Resolve the compose volume key for a docker volume name.
     *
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
     * Find the .env file path from manifest.
     *
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     */
    private function findEnvPath(array $manifestComposeFiles, string $restoredRoot): ?string
    {
        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'];
            if ($status === 'failed') {
                continue;
            }

            foreach ($entry['files'] as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $base = basename($manifestPath);
                if ($base === '.env') {
                    return $restoredRoot.'/'.ltrim($manifestPath, '/');
                }
            }
        }

        return null;
    }

    /**
     * Build databases from db_dumps.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  Collection<int, Collection<int, StorageItem>>  $storageItems
     * @param  list<array>  $manifestDbDumps
     * @param  array<string, string>  $composeYaml
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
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
    private function buildDatabases(
        Collection $subjectApplications,
        Collection $storageItems,
        array $manifestDbDumps,
        string $restoredRoot,
        array $composeYaml,
        array $manifestComposeFiles,
    ): array {
        $databases = [];

        // Build list of restored compose file paths
        $projectComposePaths = [];
        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'];
            if ($status === 'failed') {
                continue;
            }

            foreach ($entry['files'] as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $base = basename($manifestPath);
                if ($base === '.env') {
                    continue;
                }
                $restoredPath = $restoredRoot.'/'.ltrim($manifestPath, '/');
                if (isset($composeYaml[$restoredPath])) {
                    $projectComposePaths[] = $restoredPath;
                }
            }
        }

        $declaredVolumes = $this->parseDeclaredVolumes($composeYaml, $manifestComposeFiles, $restoredRoot);

        foreach ($subjectApplications as $app) {
            $engine = null;
            if ($app->image !== null && $app->image !== '') {
                $engine = DatabaseContainerDetector::engineFor($app->image);
            }
            if ($engine === null) {
                continue;
            }

            $serviceName = $app->compose_service ?? '';
            $containerName = $app->container_name ?? '';

            // Find matching db_dump
            $dump = null;
            foreach ($manifestDbDumps as $dbDump) {
                $dumpProject = $dbDump['compose_project'] ?? '';
                $projectMatches = ($dumpProject === ($app->compose_project ?? ''))
                    || (($app->compose_project ?? '') === 'unknown' && in_array($dumpProject, ['unknown', null, ''], true));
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
                // No dump for this service; skip (will boot from restored volume)
                continue;
            }

            // Build detected-db array for deriveCredentials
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
                throw new InvalidArgumentException("cannot derive database credentials for service {$serviceName}");
            }

            $volumeKeys = $this->getDatabaseServiceVolumeKeys($app->compose_project ?? '', $serviceName, $composeYaml, $projectComposePaths);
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
                'dump_source' => $restoredRoot.'/'.ltrim($dump['dump_path'], '/'),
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
     * @return list<string>
     */
    private function getDatabaseServiceVolumeKeys(
        string $project,
        string $serviceName,
        array $composeYaml,
        array $projectComposePaths,
    ): array {
        $volumeKeys = [];

        foreach ($projectComposePaths as $path) {
            if (! isset($composeYaml[$path])) {
                continue;
            }
            $yaml = $composeYaml[$path];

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

                if (isset($parsed['services']) && is_array($parsed['services'])) {
                    foreach ($parsed['services'] as $svcName => $svcConfig) {
                        if ($svcName !== $serviceName) {
                            continue;
                        }
                        if (! isset($svcConfig['volumes']) || ! is_array($svcConfig['volumes'])) {
                            continue;
                        }
                        foreach ($svcConfig['volumes'] as $volumeSpec) {
                            if (is_string($volumeSpec)) {
                                $parts = explode(':', $volumeSpec, 2);
                                $key = $parts[0];
                                $volumeKeys[] = $key;
                            } elseif (is_array($volumeSpec) && isset($volumeSpec['source'])) {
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

        if ($mountPath === $dataDir) {
            return true;
        }

        if (str_starts_with($mountPath, $dataDir.'/')) {
            return true;
        }

        if (str_starts_with($dataDir, $mountPath.'/')) {
            return true;
        }

        return false;
    }
}
