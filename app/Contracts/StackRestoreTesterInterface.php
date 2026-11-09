<?php

namespace App\Contracts;

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunStatus;
use App\Exceptions\RestoreTestStageException;
use App\Models\Server;
use App\Services\Verification\RestoreTestSubject;

/**
 * Boots a restored compose stack for a verified restore test and polls it until
 * it is ready (or fails).
 */
interface StackRestoreTesterInterface
{
    /**
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<mixed>,
     *     databases: list<mixed>,
     *     verification?: bool,
     * }  $project
     * @return array{status: VerificationRunStatus, health_check: string, rto_seconds: int, services: array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>, error: ?string, failure_class: ?RestoreTestFailureClass, failing_service: string|null}
     *
     * @throws RestoreTestStageException On launch failure.
     */
    public function run(Server $server, array $project, RestoreTestSubject $subject): array;
}
