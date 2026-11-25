<?php

namespace App\Contracts;

use App\Models\Server;
use App\Services\Verification\RestoreTestSubject;

/**
 * Renders one Stack verification unit into a scratch compose project.
 *
 * @phpstan-import-type Project from \App\Contracts\StackDatabaseBooterInterface
 */
interface StackVerificationProjectBuilderInterface
{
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
     * @param  list<array{project: mixed, service: string, path: string}>  $droppedEnvFiles  Collected dropped env_file entries (by reference)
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
        array &$droppedEnvFiles = [],
    ): array;
}
