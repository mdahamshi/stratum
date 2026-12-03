<?php

use App\Contracts\StackDatabaseBooterInterface;
use App\Contracts\StackRestoreTesterInterface;
use App\Contracts\StackVerificationProjectBuilderInterface;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Enums\BackupStatus;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\VerificationRunLifecycle;

uses()->group('verification');

function makeDroppedEnvRunner(Server $server, array &$executed, array $droppedEntries = [], array $skippedVolumes = []): RestoreTestRunner
{
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
        'runtime_env' => ['PORT=80'],
    ]);

    $selector = Mockery::mock(RestoreTestSubjectSelector::class);
    $selector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "my-stack\0/opt/stack",
                displayName: 'My Stack',
                applications: collect([$application]),
                size: 1024,
            ),
        ]));

    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => ['/var/tmp/stratum/1/1/compose'],
    ]);

    [$rootTree] = recordingRootTree($executor);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->once()->andReturn([
        'composeYaml' => [
            '/restored/opt/stack/docker-compose.yml' => 'version: "3"',
        ],
        'bindMap' => [],
        'images' => ['web' => 'nginx:latest'],
        'volumes' => [],
        'envPath' => null,
        'databases' => [],
        'projectName' => 'my-stack',
        'workingDir' => '/opt/stack',
        'skippedVolumes' => $skippedVolumes,
    ]);

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturnUsing(function (
            $srv,
            $subj,
            $runId,
            $target,
            $composeYaml,
            $bindMap,
            $images,
            $volumes,
            $envPath,
            $databases,
            $projectName,
            $workingDir,
            $droppedBinds = [],
            $emptyBindMounts = [],
            &$droppedEnvFiles = null,
        ) use ($droppedEntries) {
            if ($droppedEntries !== []) {
                $droppedEnvFiles = $droppedEntries;
            }

            return [
                'slug' => 'stratum-verify',
                'deploy_path' => '/deploy',
                'compose_dir' => '/deploy/compose',
                'services' => [['name' => 'web', 'image' => 'nginx:latest', 'engine' => null]],
                'binds' => [],
                'volumes' => [],
                'databases' => [],
                'env' => null,
                'error' => null,
            ];
        });

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->once()->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andReturn([
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 10,
        'services' => [],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $rootTree),
        new RestoreTreeRetention($executor, $rootTree),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: $rootTree,
    );

    // store backup id on run later
    return $runner;
}

it('collects dropped env files into the run results for a stack verification', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    // make backup discoverable by scoreCalculator? prepare uses latestCompletedBackup
    // Ensure server has no other backups
    $executed = [];
    $runner = makeDroppedEnvRunner($server, $executed, [
        ['project' => 'my-stack', 'service' => 'web', 'path' => '/data/coolify/source/.env'],
    ]);

    // Run prepare requires backup; latestCompletedBackup queries by server and completed status
    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    // inject backup_id manually if prepare didn't find backup? It should.
    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results['dropped_env_files'] ?? null)->toBe([
        ['project' => 'my-stack', 'service' => 'web', 'path' => '/data/coolify/source/.env'],
    ]);
});

it('leaves results without dropped_env_files when no unmatched entries', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $executed = [];
    $runner = makeDroppedEnvRunner($server, $executed, []);

    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results)->not->toHaveKey('dropped_env_files');
});

it('merges dropped_env_files alongside pre-existing result keys', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $executed = [];
    $runner = makeDroppedEnvRunner($server, $executed, [
        ['project' => 'my-stack', 'service' => 'web', 'path' => '/data/coolify/source/.env'],
    ]);

    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    // pre-existing key from prepare
    expect($run->results)->toHaveKey('backup_id');

    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results)->toHaveKey('backup_id')
        ->and($run->results)->toHaveKey('dropped_env_files');
});

function makeDroppedEnvRunnerTwoSubjects(Server $server, array &$executed, array $skippedVolumesPerSubject = []): RestoreTestRunner
{
    $application1 = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web1',
        'container_name' => 'web1',
        'compose_project' => 'stack-a',
        'compose_working_dir' => '/opt/stack-a',
        'compose_service' => 'web',
        'runtime_env' => ['PORT=80'],
    ]);
    $application2 = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web2',
        'container_name' => 'web2',
        'compose_project' => 'stack-b',
        'compose_working_dir' => '/opt/stack-b',
        'compose_service' => 'web',
        'runtime_env' => ['PORT=80'],
    ]);

    $selector = Mockery::mock(RestoreTestSubjectSelector::class);
    $selector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "stack-a\0/opt/stack-a",
                displayName: 'Stack A',
                applications: collect([$application1]),
                size: 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "stack-b\0/opt/stack-b",
                displayName: 'Stack B',
                applications: collect([$application2]),
                size: 1024,
            ),
        ]));

    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => ['/var/tmp/stratum/1/1/compose'],
    ]);

    [$rootTree] = recordingRootTree($executor);

    $inputCounter = 0;
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->andReturnUsing(function () use (&$inputCounter, $skippedVolumesPerSubject) {
        $index = $inputCounter++;

        return [
            'composeYaml' => ['/restored/opt/stack/docker-compose.yml' => 'version: "3"'],
            'bindMap' => [],
            'images' => ['web' => 'nginx:latest'],
            'volumes' => [],
            'envPath' => null,
            'databases' => [],
            'projectName' => 'my-stack',
            'workingDir' => '/opt/stack',
            'skippedVolumes' => $skippedVolumesPerSubject[$index] ?? [],
        ];
    });
    $counter = 0;
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')
        ->andReturnUsing(function (
            $srv,
            $subj,
            $runId,
            $target,
            $composeYaml,
            $bindMap,
            $images,
            $volumes,
            $envPath,
            $databases,
            $projectName,
            $workingDir,
            $droppedBinds = [],
            $emptyBindMounts = [],
            &$droppedEnvFiles = null,
        ) use (&$counter) {
            $counter++;
            $droppedEnvFiles = [
                ['project' => 'stack-'.chr(96 + $counter), 'service' => 'web', 'path' => '/env/'.$counter],
            ];

            return [
                'slug' => 'stratum-verify',
                'deploy_path' => '/deploy',
                'compose_dir' => '/deploy/compose',
                'services' => [['name' => 'web', 'image' => 'nginx:latest', 'engine' => null]],
                'binds' => [],
                'volumes' => [],
                'databases' => [],
                'env' => null,
                'error' => null,
            ];
        });

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->andReturn([
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 10,
        'services' => [],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                ['project' => 'stack-a', 'working_dir' => '/opt/stack-a', 'files' => ['/x'], 'status' => 'ok'],
                ['project' => 'stack-b', 'working_dir' => '/opt/stack-b', 'files' => ['/y'], 'status' => 'ok'],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $rootTree),
        new RestoreTreeRetention($executor, $rootTree),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: $rootTree,
    );

    return $runner;
}

it('appends dropped_env_files across multiple stack subjects', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                ['project' => 'stack-a', 'working_dir' => '/opt/stack-a', 'files' => ['/x'], 'status' => 'ok'],
                ['project' => 'stack-b', 'working_dir' => '/opt/stack-b', 'files' => ['/y'], 'status' => 'ok'],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $executed = [];
    $runner = makeDroppedEnvRunnerTwoSubjects($server, $executed);

    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results['dropped_env_files'] ?? null)->toBe([
        ['project' => 'stack-a', 'service' => 'web', 'path' => '/env/1'],
        ['project' => 'stack-b', 'service' => 'web', 'path' => '/env/2'],
    ]);
});

it('merges skipped_volumes alongside pre-existing result keys', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $executed = [];
    $runner = makeDroppedEnvRunner($server, $executed, [], [
        ['project' => 'my-stack', 'volume' => 'orphan-data', 'message' => 'volume orphan-data is not declared in the compose files of project my-stack'],
    ]);

    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    // pre-existing key from prepare
    expect($run->results)->toHaveKey('backup_id');

    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results)->toHaveKey('backup_id')
        ->and($run->results['skipped_volumes'] ?? null)->toBe([
            ['project' => 'my-stack', 'volume' => 'orphan-data', 'message' => 'volume orphan-data is not declared in the compose files of project my-stack'],
        ]);
});

it('appends skipped_volumes across multiple stack subjects', function (): void {
    config(['verification.health_check_timeout_seconds' => 300, 'backup.poll_interval_ms' => 10, 'verification.poll_interval_ms' => 10]);

    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create(['driver' => 's3']);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12,
    ]);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => [
            'compose_files' => [
                ['project' => 'stack-a', 'working_dir' => '/opt/stack-a', 'files' => ['/x'], 'status' => 'ok'],
                ['project' => 'stack-b', 'working_dir' => '/opt/stack-b', 'files' => ['/y'], 'status' => 'ok'],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => ['/var/tmp/stratum/1/1/compose']],
        ],
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $executed = [];
    $runner = makeDroppedEnvRunnerTwoSubjects($server, $executed, [
        [['project' => 'stack-a', 'volume' => 'orphan-a', 'message' => 'volume orphan-a is not declared in the compose files of project stack-a']],
        [['project' => 'stack-b', 'volume' => 'orphan-b', 'message' => 'volume orphan-b is not declared in the compose files of project stack-b']],
    ]);

    $lifecycle = app(VerificationRunLifecycle::class);
    $lifecycle->adopt($run);
    $run->refresh();

    $runner->prepare($run);
    $run->refresh();
    while ($runner->verifyNext($run)) {
        $run->refresh();
    }
    $run->refresh();
    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }
    $run->refresh();

    expect($run->results['skipped_volumes'] ?? null)->toBe([
        ['project' => 'stack-a', 'volume' => 'orphan-a', 'message' => 'volume orphan-a is not declared in the compose files of project stack-a'],
        ['project' => 'stack-b', 'volume' => 'orphan-b', 'message' => 'volume orphan-b is not declared in the compose files of project stack-b'],
    ]);
});
