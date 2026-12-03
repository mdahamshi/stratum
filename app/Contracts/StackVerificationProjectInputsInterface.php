<?php

namespace App\Contracts;

use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Builds the inputs for StackVerificationProjectBuilder from a restored stack backup.
 */
interface StackVerificationProjectInputsInterface
{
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
    ): array;
}
