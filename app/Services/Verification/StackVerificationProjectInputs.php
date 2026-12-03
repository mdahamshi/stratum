<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Data\Deploy\StackPlanIssue;
use App\Enums\MountType;
use App\Enums\StackPlanIssueKind;
use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Backup\BackupImageReferences;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Shared\ComposeInputResolver;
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
        private readonly ComposeInputResolver $composeInputResolver,
        private readonly ManifestComposeScope $composeScope,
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
     *     emptyBindMounts?: array<string, string>,
     *     skippedVolumes?: list<array{project: string, volume: string, message: string}>,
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
        string $projectName,
        string $workingDir,
        ?array $snapshotPaths = null,
    ): array {
        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];

        // Scope the manifest compose entries to the passed project/working dir so
        // foreign projects' files are never read, staged, or included.
        $scopedComposeFiles = $this->composeScope->scope($manifestComposeFiles, $projectName, $workingDir);
        if ($scopedComposeFiles === []) {
            throw new RuntimeException(
                "No manifest compose entry found for project {$projectName} with working dir {$workingDir}"
            );
        }

        // 1. Read restored compose files into a map (absolute restored path => YAML contents)
        $composeYaml = $this->readRestoredComposeFiles($source, $restoredRoot, $scopedComposeFiles);

        // Resolve build-only services (build: with no image:) whose conventional
        // image '<projectName>-<service>' exists on the source host, via a read-only
        // docker image inspect. These have no Application row and no manifest entry.
        $buildOnlyImages = $this->resolveBuildOnlyImages($source, $projectName, $composeYaml);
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

        // Enrich applications with metadata labels that the shared service expects.
        // Clone each application to avoid mutating the caller's models.
        // Only set com.docker.compose.service from compose_service; drop com.docker.compose.container-name.
        $enrichedApplications = $subjectApplications->map(function (Application $app) {
            $clone = clone $app;
            $metadata = $clone->metadata ?? [];
            $metadata['labels'] = $metadata['labels'] ?? [];
            // The shared service uses metadata['labels']['com.docker.compose.service'] for service name
            if ($clone->compose_service !== null && $clone->compose_service !== '') {
                $metadata['labels']['com.docker.compose.service'] = $clone->compose_service;
            }
            // Do NOT set com.docker.compose.container-name - it is not used by the shared builder
            $clone->metadata = $metadata;

            return $clone;
        })->values();

        // 6. Delegate to shared StackProjectPlanBuilder for binds, volumes, databases
        // Verification includes database volumes (they're needed for DB boot)
        // requireDatabaseDumps=false so DB entries are built even without dumps (boot from restored volume)
        $plan = $this->planBuilder->build(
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

        // Classify issues by kind — no string matching on builder prose.
        $skippedVolumes = [];
        foreach ($plan['issues'] as $issue) {
            /** @var StackPlanIssue $issue */
            match ($issue->kind) {
                StackPlanIssueKind::UndeclaredVolume => (function () use ($issue, &$skippedVolumes): void {
                    Log::warning('verification orphaned volume skipped', [
                        'project' => $issue->project,
                        'volume' => $issue->volumeName,
                        'message' => $issue->message,
                    ]);
                    $skippedVolumes[] = [
                        'project' => $issue->project,
                        'volume' => $issue->volumeName,
                        'message' => $issue->message,
                    ];
                })(),
                StackPlanIssueKind::ExternalVolume => throw new InvalidArgumentException(
                    str_replace('deploy cannot remap', 'verification cannot remap', $issue->message)
                ),
                StackPlanIssueKind::MissingDump, StackPlanIssueKind::CredentialDerivation, StackPlanIssueKind::AmbiguousExcludedSource => null,
            };
        }

        // Surface dropped database inputs: when the plan still carries an error after the
        // volume-error block above (i.e. a database-construction failure) and no database
        // entries were built, log it. Volume errors have already thrown; do not log them.
        // Missing-dump cases do not produce an error here and keep their DB entry.
        if (! empty($plan['error']) && empty($plan['databases'])) {
            Log::warning('verification database inputs dropped', ['error' => $plan['error']]);
        }

        // 7. Transform plan output to verification runner shapes
        $bindTransform = $this->transformBinds($plan['binds'], $restoredRoot, $snapshotPaths, $source);
        $bindMap = $bindTransform['bindMap'];
        $droppedBinds = $bindTransform['droppedBinds'];
        $emptyBindMounts = $bindTransform['emptyBindMounts'];
        if ($droppedBinds !== []) {
            Log::warning('verification bind inputs dropped', ['host_paths' => $droppedBinds]);
        }
        $images = $this->transformImages($plan['services'], $subjectApplications, $backup);
        // Merge in build-only services resolved via docker image inspect, skipping
        // any service already present in the images map.
        foreach ($buildOnlyImages as $serviceName => $candidate) {
            if (! isset($images[$serviceName])) {
                $images[$serviceName] = $candidate;
            }
        }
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
            'emptyBindMounts' => $emptyBindMounts,
            'skippedVolumes' => $skippedVolumes,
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
                $restoredPath = $this->composeInputResolver->restoredPath($restoredRoot, $manifestPath);

                // Skip if already read
                if (isset($composeYaml[$restoredPath])) {
                    continue;
                }

                // Read the file from the remote host without suppressing errors
                $quotedPath = ShellQuote::quote($restoredPath);
                $result = $this->executor->execute($server, 'cat '.$quotedPath);

                if (! $result->failed()) {
                    // Command succeeded
                    if (trim($result->stdout) === '') {
                        // Optional empty file - skip
                        continue;
                    }
                    $composeYaml[$restoredPath] = $result->stdout;
                } else {
                    // Command failed - check if it's a missing file (ENOENT)
                    $stderr = trim($result->stderr);
                    if (str_contains($stderr, 'No such file or directory')) {
                        // Optional missing file - skip
                        continue;
                    }
                    // Any other error - throw with path and stderr
                    throw new RuntimeException("cannot read restored compose file {$restoredPath}: {$stderr}");
                }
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
                $restoredPath = $this->composeInputResolver->restoredPath($restoredRoot, $manifestPath);
                if (isset($composeYaml[$restoredPath])) {
                    $projectComposePaths[] = $restoredPath;
                }
            }
        }

        return $projectComposePaths;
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
                    return $this->composeInputResolver->restoredPath($restoredRoot, $manifestPath);
                }
            }
        }

        return null;
    }

    /**
     * Transform binds from plan format to verification runner format.
     *
     * Partitions binds into those whose host_path is restored (mapped into
     * bindMap) and those that are not (classified into droppedBinds or
     * emptyBindMounts based on a read-only directory probe).
     *
     * @param  list<array{host_path: string, source: string, destination: string, move: bool}>  $binds
     * @param  list<string>|null  $snapshotPaths
     * @return array{bindMap: array<string, string>, droppedBinds: list<string>, emptyBindMounts: array<string, string>}
     */
    private function transformBinds(array $binds, string $restoredRoot, ?array $snapshotPaths, Server $server): array
    {
        $bindMap = [];
        $droppedBinds = [];
        $emptyBindMounts = [];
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

                    // Probe the host path: test -d to check if it's a directory
                    $quotedPath = ShellQuote::quote($hostPath);
                    $result = $this->executor->execute($server, 'test -d '.$quotedPath);

                    if (! $result->failed()) {
                        // It's a directory - add to emptyBindMounts with a stable compose-safe key
                        $key = 'bind_'.substr(sha1($hostPath), 0, 10);
                        $emptyBindMounts[$hostPath] = $key;
                    } else {
                        // Not a directory (or doesn't exist) - add to droppedBinds
                        $droppedBinds[] = $hostPath;
                    }
                }
            }
        }

        return ['bindMap' => $bindMap, 'droppedBinds' => $droppedBinds, 'emptyBindMounts' => $emptyBindMounts];
    }

    /**
     * Transform services from plan format to verification runner images map.
     *
     * Prefers the backup manifest image reference (from BackupImageReferences)
     * over the owning application's image_digest, which in turn is preferred
     * over the plan image reference.
     *
     * @param  list<array{name: string, image: string, engine: string|null}>  $services
     * @param  Collection<int, Application>  $subjectApplications
     * @return array<string, string> compose service name => image
     */
    private function transformImages(array $services, Collection $subjectApplications, Backup $backup): array
    {
        // Build a lookup: compose_service => application
        $appByService = [];
        foreach ($subjectApplications as $app) {
            if ($app->compose_service !== null && $app->compose_service !== '') {
                $appByService[$app->compose_service] = $app;
            }
        }

        $backupImageReferences = BackupImageReferences::fromBackup($backup);

        $images = [];
        foreach ($services as $service) {
            $serviceName = $service['name'];
            $planImage = $service['image'];

            if ($serviceName === '' || $planImage === '') {
                continue;
            }

            // Prefer the backup manifest image reference if available
            if (isset($appByService[$serviceName])) {
                $app = $appByService[$serviceName];
                $backupReference = $backupImageReferences->referenceFor($app);
                if ($backupReference !== '') {
                    $images[$serviceName] = $backupReference;

                    continue;
                }

                // Fall back to application's image_digest
                $digest = $app->image_digest;
                if ($digest !== null && $digest !== '') {
                    $images[$serviceName] = $digest;

                    continue;
                }
            }

            // Fall back to the plan image reference
            $images[$serviceName] = $planImage;
        }

        return $images;
    }

    /**
     * Resolve build-only compose services (build: with no image:) whose conventional
     * image '<projectName>-<service>' exists on the source host.
     *
     * @param  array<string, string>  $composeYaml
     * @return array<string, string> compose service name => candidate image
     */
    private function resolveBuildOnlyImages(Server $server, string $projectName, array $composeYaml): array
    {
        $resolved = [];

        foreach ($composeYaml as $yaml) {
            $documents = ComposeInputResolver::documents((string) $yaml);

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

                if (! is_array($parsed) || ! isset($parsed['services']) || ! is_array($parsed['services'])) {
                    continue;
                }

                foreach ($parsed['services'] as $serviceName => $serviceConfig) {
                    if (! is_string($serviceName) || $serviceName === '') {
                        continue;
                    }
                    if (! is_array($serviceConfig)) {
                        continue;
                    }
                    if (! array_key_exists('build', $serviceConfig)) {
                        continue;
                    }
                    // Skip services that already declare an image.
                    if (array_key_exists('image', $serviceConfig) && is_string($serviceConfig['image']) && $serviceConfig['image'] !== '') {
                        continue;
                    }

                    if (isset($resolved[$serviceName])) {
                        continue;
                    }

                    $candidate = $projectName.'-'.$serviceName;
                    $result = $this->executor->execute($server, 'docker image inspect '.ShellQuote::quote($candidate));

                    if (! $result->failed()) {
                        $resolved[$serviceName] = $candidate;
                    }
                }
            }
        }

        return $resolved;
    }
}
