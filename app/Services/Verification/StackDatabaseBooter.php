<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestFailureClass;
use App\Exceptions\RestoreTestStageException;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\DatabaseImporter;
use App\Support\ShellQuote;
use RuntimeException;

/**
 * Boots a stack's database services from a restored volume.
 *
 * When the data volume was restored, the database container is started against
 * the restored data and polled for readiness (no dump import is performed).
 * Otherwise the importer runs its full import flow.
 */
final class StackDatabaseBooter
{
    private readonly DatabaseImporter $importer;

    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly ComposeCommandBuilder $compose,
        ?DatabaseImporter $importer = null,
    ) {
        $this->importer = $importer ?? new DatabaseImporter($executor, $compose);
    }

    /**
     * @param  array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>}  $project
     */
    public function boot(Server $server, array $project, bool $volumeRestored): void
    {
        if (! $volumeRestored) {
            $this->importer->import($server, $project);

            return;
        }

        $timeout = (int) config('restore.stack_db_timeout_seconds', 300);
        $upTimeout = (int) config('deploy.up_timeout_seconds', 900);

        foreach ($project['databases'] as $db) {
            $service = (string) $db['service'];

            try {
                $cmd = $this->compose->build($project, 'up -d '.ShellQuote::quote($service));
                $result = $this->executor->execute($server, $cmd, $upTimeout);

                if ($result->failed()) {
                    $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
                    throw new RuntimeException("docker compose up -d {$service} failed: {$errorTail}");
                }

                $this->importer->waitForReady($server, $project, $db, $timeout);
            } catch (RestoreTestStageException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new RestoreTestStageException(RestoreTestFailureClass::DbBoot, $e);
            }
        }
    }
}
