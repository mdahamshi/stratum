<?php

namespace App\Services\Deploy;

use App\Models\Application;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\BackupImageReferences;
use App\Services\Shared\ComposeInputResolver;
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
    public function __construct(
        private readonly StackProjectPlanBuilder $stackProjectPlanBuilder,
        private readonly ComposeInputResolver $composeInputResolver,
    ) {}

    /**
     * @param  array<string, string>  $composeYaml  Map of absolute restored compose-file path => YAML contents
     * @param  array<int, string>  $excludedSourcePaths  Map of storage_item_id => provided source path for excluded mounts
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
    public function build(Restore $restore, string $deployRoot, array $composeYaml, array $excludedSourcePaths = []): array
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

        // Resolve backup image references for this restore's backup
        $imageReferences = BackupImageReferences::fromBackup($backup);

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

            // Collect restored paths for this project's compose files (non-.env files)
            $restoredPaths = [];
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                $restoredPath = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);
                if (isset($composeYaml[$restoredPath])) {
                    $restoredPaths[] = $restoredPath;
                }
            }

            if ($restoredPaths === []) {
                continue;
            }

            $files = $this->composeInputResolver->files($composeDir, $restoredPaths);

            // Find .env path: only emit an env entry when the manifest .env restored
            // path is actually present in $composeYaml. The first .env whose restored
            // path exists in $composeYaml wins; absent .env paths never set $envSourcePath.
            $envSourcePath = null;
            foreach ($manifestPaths as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                if (basename($manifestPath) === '.env') {
                    $candidate = $this->composeInputResolver->restoredPath($targetPath, $manifestPath);
                    if (isset($composeYaml[$candidate])) {
                        $envSourcePath = $candidate;

                        break;
                    }
                }
            }
            $env = $envSourcePath !== null ? $this->composeInputResolver->env($composeDir, $envSourcePath) : null;

            if ($files === [] && $env === null) {
                continue;
            }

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

            // Build project-specific storage items collection
            $projectStorageItems = collect();
            foreach ($projectApps as $app) {
                $projectStorageItems->put($app->id, $storageItems->get($app->id, collect()));
            }

            // Delegate to shared StackProjectPlanBuilder for per-project construction
            $projectPlan = $this->stackProjectPlanBuilder->build(
                targetPath: $targetPath,
                projectName: $project,
                workingDir: $workingDir,
                slug: $slug,
                deployPath: $deployPath,
                composeDir: $composeDir,
                composeYaml: $composeYaml,
                projectComposePaths: $projectComposePaths,
                envSourcePath: $env['source'] ?? null,
                applications: array_values($projectApps->all()),
                storageItems: $projectStorageItems,
                manifestDbDumps: $manifestDbDumps,
                dumpProjectKey: $dumpProjectKey,
                includeDatabaseVolumes: $isUnlabelled,
                excludedSourcePaths: $excludedSourcePaths,
                imageOverrides: $imageReferences->serviceDigests($project, $workingDir),
            );

            // Merge resolution error with builder errors
            $error = $resolutionError;
            if ($projectPlan['error'] !== null) {
                $error = $error ? $error.'; '.$projectPlan['error'] : $projectPlan['error'];
            }
            $projectPlan['error'] = $error;

            $projects[] = $projectPlan;
        }

        return [
            'deploy_root' => $deployRoot,
            'projects' => $projects,
        ];
    }
}
