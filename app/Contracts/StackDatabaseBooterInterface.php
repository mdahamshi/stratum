<?php

namespace App\Contracts;

use App\Exceptions\RestoreTestStageException;
use App\Models\Server;

/**
 * Boots a stack's database services from a restored volume.
 *
 * @phpstan-type Project array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>}
 */
interface StackDatabaseBooterInterface
{
    /**
     * @param  Project  $project
     * @param  array<string, bool>  $volumeRestoredByService  Maps service name to whether its data volume was restored
     *
     * @throws RestoreTestStageException
     */
    public function boot(Server $server, array $project, array $volumeRestoredByService): void;
}
