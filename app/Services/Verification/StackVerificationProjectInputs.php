<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Enums\MountType;
use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Support\ShellQuote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Builds the inputs for StackVerificationProjectBuilder from a restored stack backup.
 *
 * Delegates to the shared StackProjectPlanBuilder for compose-file resolution,
 * bind/volume construction, declared-volume parsing, and database/credential construction.
 */
final class StackVerificationProjectInputs implements StackVerificationProjectInputsInterface
{
    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly StackProjectPlanBuilder $planBuilder,
    ) {}

    /**
     * Build all inputs needed by StackVerificationProjectBuilder::build().
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  list<string>|null  $snapshotPaths
     * @return array{
     *     composeYaml: array<string, string>,
     *     bindMap: array<string, string>,
     *     droppedBinds?: list<string>,
     *     images: array<string, string>,
     *     volumes: list<array{key: string, source: string, destination: string, restored?: bool}>,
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
        ?array $snapshotPaths = null,
    ): array {
        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];

        // Determine project name and working_dir from the subject applications first
        // (falling back to the manifest only when the applications lack them).
        $projectName = $this->resolveProjectName($subjectApplications, $manifestComposeFiles);
        $workingDir = $this->resolveWorkingDir($subjectApplications, $projectName, $manifestComposeFiles);

        // Scope the manifest compose entries to this subject project/working dir so
        // foreign projects' files are never read, staged, or included.
        $scopedComposeFiles = $this->scopeComposeFilesToProject($manifestComposeFiles, $projectName, $workingDir);
        if ($scopedComposeFiles === []) {
            throw new RuntimeException(
                "No manifest compose entry found for project {$projectName} with working dir {$workingDir}"
            );
        }

        // 1. Read restored compose files into a map (absolute restored path => YAML contents)
        $composeYaml = $this->readRestoredComposeFiles($source, $restoredRoot, $scopedComposeFiles);

        // 3. Get all storage items for the subject applications
        $applicationIds = $subjectApplications->pluck('id')->all();
        /** @var Collection<int, Collection<int, StorageItem>> $storageItems */
        $storageItems = StorageItem::whereIn('application_id', $applicationIds)
            ->whereNotNull('host_path')
            ->get()
            ->groupBy('application_id');

        // 4. Build list of restored compose file paths (non-.env) for this project
        $projectComposePaths = $this->collectProjectComposePaths($scopedComposeFiles, $restoredRoot, $composeYaml);

        // 5. Find .env path
        $envPath = $this->findEnvPath($scopedComposeFiles, $restoredRoot);

        // Enrich applications with metadata labels that the shared service expects
        $enrichedApplications = $subjectApplications->map(function (Application $app) {
            $metadata = $app->metadata ?? [];
            $metadata['labels'] = $metadata['labels'] ?? [];
            // The shared service uses metadata['labels']['com.docker.compose.service'] for service name
            if ($app->compose_service !== null && $app->compose_service !== '') {
                $metadata['labels']['com.docker.compose.service'] = $app->compose_service;
            }
            // Also set container_name label for db dump matching
            if ($app->container_name !== null && $app->container_name !== '') {
                $metadata['labels']['com.docker.compose.container-name'] = $app->container_name;
            }
            $app->metadata = $metadata;

            return $app;
        })->values();

        // 6. Delegate to shared StackProjectPlanBuilder for binds, volumes, databases
        // Verification includes database volumes (they're needed for DB boot)
        // requireDatabaseDumps=false so DB entries are built even without dumps (boot from restored volume)
        $plan = $this->planBuilder->build(
            $source,
            $backup,
            $restoredRoot,
            $projectName,
            $workingDir,
            'verify-'.$runId, // slug
            $restoredRoot.'/verification', // deployPath
            $restoredRoot.'/verification/compose', // composeDir
            $composeYaml,
            $projectComposePaths,
            $envPath,
            array_values($enrichedApplications->all()),
            $storageItems,
            $manifestDbDumps,
            null, // dumpProjectKey - use projectName as default
            true, // includeDatabaseVolumes - verification needs DB volumes for boot
            false, // requireDatabaseDumps - verification builds DB entries even without dumps
        );

        // Check for volume errors (e.g., external volumes, undeclared volumes) and re-throw
        // Database errors (missing dumps) are acceptable for verification - boot from restored volume
        if (! empty($plan['error'])) {
            $fullError = $plan['error'];
            // Check for external volume error (contains both parts due to semicolon in message)
            if (str_contains($fullError, 'volume ') && str_contains($fullError, 'is external') && str_contains($fullError, 'cannot remap')) {
                throw new InvalidArgumentException(str_replace('deploy cannot remap', 'verification cannot remap', $fullError));
            }
            // Check for undeclared volume error
            if (str_contains($fullError, 'volume ') && str_contains($fullError, 'is not declared')) {
                throw new InvalidArgumentException($fullError);
            }
            // The plan builder combines volume and database errors with '; '
            // Split and check each error for other volume errors
            $errors = explode('; ', $fullError);
            foreach ($errors as $error) {
                $error = trim($error);
                // Re-throw any other volume errors
                if (str_contains($error, 'volume ') && (
                    str_contains($error, 'is not declared') ||
                    (str_contains($error, 'is external') && str_contains($error, 'cannot remap'))
                )) {
                    $error = str_replace('deploy cannot remap', 'verification cannot remap', $error);
                    throw new InvalidArgumentException($error);
                }
                // Database errors (missing dumps, credential derivation failures) are tolerated
            }
        }

        // Surface dropped database inputs: when the plan still carries an error after the
        // volume-error block above (i.e. a database-construction failure) and no database
        // entries were built, log it. Volume errors have already thrown; do not log them.
        // Missing-dump cases do not produce an error here and keep their DB entry.
        if (! empty($plan['error']) && empty($plan['databases'])) {
            Log::warning('verification database inputs dropped', ['error' => $plan['error']]);
        }

        // 7. Transform plan output to verification runner shapes
        $bindTransform = $this->transformBinds($plan['binds'], $restoredRoot, $snapshotPaths);
        $bindMap = $bindTransform['bindMap'];
        $droppedBinds = $bindTransform['droppedBinds'];
        if ($droppedBinds !== []) {
            Log::warning('verification bind inputs dropped', ['host_paths' => $droppedBinds]);
        }
        $images = $this->transformImages($plan['services']);
        $volumes = $plan['volumes']; // Already in correct shape

        // Mark each declared volume as restored or not, based on the snapshot's
        // restored paths. Absent flag preserves legacy "treat as restored" behavior.
        if (is_array($snapshotPaths)) {
            // Collect VOLUME storage items across the subject applications.
            $volumeStorageItems = [];
            foreach ($storageItems as $appItems) {
                foreach ($appItems as $item) {
                    if ($item->mount_type !== MountType::VOLUME) {
                        continue;
                    }
                    $volumeStorageItems[] = $item;
                }
            }

            foreach ($volumes as $index => $volume) {
                $restored = false;
                foreach ($volumeStorageItems as $item) {
                    if ($item->docker_volume_name === null || $item->docker_volume_name === '') {
                        continue;
                    }
                    if (! in_array($item->host_path, $snapshotPaths, true)) {
                        continue;
                    }
                    $produced = $restoredRoot.'/var/lib/docker/volumes/'.$item->docker_volume_name.'/_data';
                    if ($produced === $volume['source']) {
                        $restored = true;
                        break;
                    }
                }
                $volumes[$index]['restored'] = $restored;
            }
        }
        $databases = $plan['databases']; // Already in correct shape (empty for services without dumps)

        return [
            'composeYaml' => $composeYaml,
            'bindMap' => $bindMap,
            'droppedBinds' => $droppedBinds,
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
                $quotedPath = ShellQuote::quote($restoredPath);
                $result = $this->executor->execute($server, 'cat '.$quotedPath.' 2>/dev/null || true');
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
     * Collect restored compose file paths for this project (excluding .env).
     *
     * @param  list<array{project?: string, working_dir?: string, files: list<string>, status: string}>  $manifestComposeFiles
     * @param  array<string, string>  $composeYaml
     * @return list<string>
     */
    private function collectProjectComposePaths(array $manifestComposeFiles, string $restoredRoot, array $composeYaml): array
    {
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

        return $projectComposePaths;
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
     * Subject application working dirs take precedence. Otherwise only manifest
     * entries belonging to the resolved subject project are considered, so a
     * foreign project's non-empty working dir can never be selected.
     *
     * @param  Collection<int, Application>  $subjectApplications
     * @param  list<array{project?: string|null, working_dir?: string|null, files: list<string>, status: string}>  $manifestComposeFiles
     */
    private function resolveWorkingDir(Collection $subjectApplications, string $projectName, array $manifestComposeFiles): string
    {
        foreach ($subjectApplications as $application) {
            if ($application->compose_working_dir !== null && $application->compose_working_dir !== '') {
                return $application->compose_working_dir;
            }
        }

        foreach ($manifestComposeFiles as $entry) {
            $entryProject = $entry['project'] ?? null;
            if ($entryProject === null) {
                $entryProject = '';
            }
            if ($entryProject !== $projectName) {
                continue;
            }

            $workingDir = $entry['working_dir'] ?? '';
            if ($workingDir !== '') {
                return $workingDir;
            }
        }

        return '';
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
     * Scope manifest compose entries to the subject project and working dir.
     *
     * @param  list<array{project?: string|null, working_dir?: string|null, files: list<string>, status: string}>  $manifestComposeFiles
     * @return list<array{project?: string|null, working_dir?: string|null, files: list<string>, status: string}>
     */
    private function scopeComposeFilesToProject(array $manifestComposeFiles, string $projectName, ?string $workingDir): array
    {
        $scoped = [];
        $normalizedWorkingDir = $workingDir === null ? '' : $workingDir;

        foreach ($manifestComposeFiles as $entry) {
            $entryProject = $entry['project'] ?? null;
            if ($entryProject === null) {
                $entryProject = '';
            }
            if ($entryProject !== $projectName) {
                continue;
            }

            $entryWorkingDir = $entry['working_dir'] ?? null;
            if ($entryWorkingDir === null) {
                $entryWorkingDir = '';
            }

            // Treat null and '' as equal for working dirs.
            $entryWorkingDir = (string) $entryWorkingDir;
            // When the subject working dir is empty, accept all of the project's entries.
            if ($normalizedWorkingDir !== '') {
                if ($entryWorkingDir !== (string) $normalizedWorkingDir) {
                    continue;
                }
            }

            $scoped[] = $entry;
        }

        return $scoped;
    }

    /**
     * Transform binds from plan format to verification runner format.
     *
     * Partitions binds into those whose host_path is restored (mapped into
     * bindMap) and those that are not (collected, deduplicated, in droppedBinds).
     *
     * @param  list<array{host_path: string, source: string, destination: string, move: bool}>  $binds
     * @param  list<string>|null  $snapshotPaths
     * @return array{bindMap: array<string, string>, droppedBinds: list<string>}
     */
    private function transformBinds(array $binds, string $restoredRoot, ?array $snapshotPaths = null): array
    {
        $bindMap = [];
        $droppedBinds = [];
        $seen = [];

        foreach ($binds as $bind) {
            $hostPath = $bind['host_path'];

            $restored = $snapshotPaths === null;
            if (! $restored) {
                foreach ($snapshotPaths as $root) {
                    $normalizedRoot = rtrim((string) $root, '/');
                    if ($normalizedRoot === '') {
                        continue;
                    }
                    if ($hostPath === $normalizedRoot || str_starts_with($hostPath, $normalizedRoot.'/')) {
                        $restored = true;
                        break;
                    }
                }
            }

            if ($restored) {
                // The plan builder uses $targetPath.$hostPath as source, which equals $restoredRoot.$hostPath
                $bindMap[$hostPath] = $restoredRoot.$hostPath;
            } else {
                if (! isset($seen[$hostPath])) {
                    $seen[$hostPath] = true;
                    $droppedBinds[] = $hostPath;
                }
            }
        }

        return ['bindMap' => $bindMap, 'droppedBinds' => $droppedBinds];
    }

    /**
     * Transform services from plan format to verification runner images map.
     *
     * @param  list<array{name: string, image: string, engine: string|null}>  $services
     * @return array<string, string> compose service name => image
     */
    private function transformImages(array $services): array
    {
        $images = [];
        foreach ($services as $service) {
            if ($service['name'] !== '' && $service['image'] !== '') {
                $images[$service['name']] = $service['image'];
            }
        }

        return $images;
    }
}
