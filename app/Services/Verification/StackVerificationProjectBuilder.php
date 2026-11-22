<?php

namespace App\Services\Verification;

use App\Contracts\StackVerificationProjectBuilderInterface;
use App\Enums\RestoreTestSubjectKind;
use App\Models\Server;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Shared\ComposeInputResolver;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Renders one Stack verification unit into a scratch compose project.
 *
 * The project is shaped like one element of DeploymentPlanner::build()['projects']
 * so the existing DeployBundleBuilder can stage it, but the compose files are
 * rewritten for same-host verification and the verification override (internal
 * network, scratch volumes, DB dump mounts) replaces the deploy override.
 *
 * Staging writes files and runs only the RootTree boundary-prep container
 * (mkdir -p + chown, or rm, through a root container). It never starts
 * workload containers.
 *
 * @phpstan-import-type Project from \App\Contracts\StackDatabaseBooterInterface
 */
final class StackVerificationProjectBuilder implements StackVerificationProjectBuilderInterface
{
    public function __construct(
        private readonly DeployBundleBuilder $bundle,
        private readonly ComposeInputResolver $composeInputResolver,
    ) {}

    /**
     * Build and stage the verification project for a Stack subject.
     *
     * @param  array<string, string>  $composeYaml  Map of absolute restored compose-file path => YAML contents
     * @param  array<string, string>  $bindMap  Map of original host path => restored scratch path
     * @param  array<string, string>  $images  Map of compose service name => image for build-only services
     * @param  list<array{key: string, source: string, destination: string, ...}>  $volumes
     * @param  list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string, ...}>  $databases
     * @param  list<string>  $droppedBinds
     * @param  array<string, string>  $emptyBindMounts  Map of host path => compose-safe key for skipped directory binds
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
     *     volumes: list<array{key: string, source: string, destination: string, ...}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string, ...}>,
     *     error: string|null,
     * }  (extends Project with verification-specific keys)
     *
     * @throws RuntimeException When the subject is not a Stack unit.
     */
    public function build(
        Server $server,
        RestoreTestSubject $subject,
        int $runId,
        string $restoredRoot,
        array $composeYaml,
        array $bindMap,
        array $images,
        array $volumes,
        ?string $envPath,
        array $databases,
        string $projectName,
        string $workingDir,
        array $droppedBinds = [],
        array $emptyBindMounts = [],
    ): array {
        if ($subject->kind !== RestoreTestSubjectKind::Stack) {
            throw new RuntimeException('stack verification project requires a Stack subject');
        }

        $slug = 'stratum-verify-'.$server->getKey().'-'.$runId.'-'.Str::slug($projectName);
        $deployPath = rtrim($restoredRoot, '/').'/verification';
        $composeDir = $deployPath.'/compose';

        $files = $this->composeInputResolver->files($composeDir, array_keys($composeYaml));
        $env = ($envPath !== null && $envPath !== '')
            ? $this->composeInputResolver->env($composeDir, $envPath)
            : null;

        $services = [];
        foreach ($images as $name => $image) {
            $services[] = ['name' => $name, 'image' => $image, 'engine' => null];
        }

        // Map each volume's destination to its source so DeployBundleBuilder::stage()
        // step 5 sees destination === source and skips moving root-owned restored
        // volume data; verificationVolumeNames() then mounts the restored source
        // path directly.
        $volumes = array_map(
            static function (array $volume): array {
                $volume['destination'] = $volume['source'];

                return $volume;
            },
            $volumes,
        );

        $stagedBasenames = array_map(
            static fn (array $file): string => basename((string) $file['destination']),
            $files,
        );
        if ($env !== null) {
            $stagedBasenames[] = '.env';
        }
        $stagedBasenames = array_values(array_unique($stagedBasenames));

        $project = [
            'project' => $projectName,
            'working_dir' => $workingDir,
            'slug' => $slug,
            'deploy_path' => $deployPath,
            'compose_dir' => $composeDir,
            'files' => $files,
            'env' => $env,
            'services' => $services,
            'binds' => [],
            'volumes' => $volumes,
            'databases' => $databases,
            'verification' => true,
            'error' => null,
        ];

        $this->bundle->stage($server, $project, [
            'working_dir' => $workingDir,
            'bind_map' => $bindMap,
            'dropped_binds' => $droppedBinds,
            'empty_bind_mounts' => $emptyBindMounts,
            'staged_basenames' => $stagedBasenames,
            'images' => $images,
            'network' => $slug.'-net',
            'stratum_run' => $runId,
            'volumes' => $this->verificationVolumeNames($volumes),
            'volume_names' => $this->verificationVolumeScopedNames($volumes, $slug, $emptyBindMounts),
            'database_mounts' => $this->verificationDatabaseMounts($databases),
            'mem_limit' => $this->resolvedMemoryCap(),
            'cpus' => $this->resolvedCpuCap(),
        ]);

        return $project;
    }

    /**
     * @param  list<array{key: string, source: string, destination: string, ...}>  $volumes
     * @return array<string, string>
     */
    private function verificationVolumeNames(array $volumes): array
    {
        $names = [];
        foreach ($volumes as $volume) {
            // A volume explicitly marked restored=false is launched empty (name-only),
            // so it must not bind-mount the missing restored path.
            if (array_key_exists('restored', $volume) && $volume['restored'] === false) {
                continue;
            }

            $names[$volume['key']] = $volume['destination'];
        }

        return $names;
    }

    /**
     * @param  list<array{key: string, source: string, destination: string, ...}>  $volumes
     * @param  array<string, string>  $emptyBindMounts  Map of host path => compose-safe key
     * @return array<string, string>
     */
    private function verificationVolumeScopedNames(array $volumes, string $slug, array $emptyBindMounts = []): array
    {
        $names = [];
        foreach ($volumes as $volume) {
            $names[$volume['key']] = $slug.'_'.$volume['key'];
        }

        // Add empty bind mounts as name-only volumes with run-scoped names
        foreach ($emptyBindMounts as $hostPath => $key) {
            $names[$key] = $slug.'_'.$key;
        }

        return $names;
    }

    /**
     * @param  list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string, ...}>  $databases
     * @return array<string, list<string>>
     */
    private function verificationDatabaseMounts(array $databases): array
    {
        $mounts = [];
        foreach ($databases as $database) {
            // Skip entries with an empty dump_source so no `.:/stratum-dumps:ro`
            // mount is staged for databases that have no dump to restore.
            if ($database['dump_source'] === '') {
                continue;
            }

            $mounts[$database['service']][] = dirname($database['dump_source']).':'.$database['dump_mount'].':ro';
        }

        return $mounts;
    }

    /**
     * Resolve the memory cap string for verification compose services from
     * `restore.scratch_memory_limit`, falling back to `1g`.
     */
    private function resolvedMemoryCap(): string
    {
        $pattern = '/^[1-9]\d*[bkmg]?$/i';

        $configValue = config('restore.scratch_memory_limit');

        if (is_string($configValue) && preg_match($pattern, $configValue) === 1) {
            return $configValue;
        }

        return '1g';
    }

    /**
     * Resolve the CPU cap string for verification compose services from
     * `restore.scratch_cpu_limit`, falling back to `1.0`.
     */
    private function resolvedCpuCap(): string
    {
        $default = '1.0';
        $pattern = '/^\d+(\.\d+)?$/';

        $value = config('restore.scratch_cpu_limit', $default);

        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            return $default;
        }

        return $value;
    }
}
