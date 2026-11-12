<?php

use App\Contracts\StackDatabaseBooterInterface;
use App\Contracts\StackRestoreTesterInterface;
use App\Contracts\StackVerificationProjectBuilderInterface;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\Tier;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunStatus;
use App\Exceptions\BuiltImageFidelityException;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;

/**
 * Build a runner whose subject selector is the supplied mock.
 */
function makeUnverifiableRestoreRunner(
    Server $server,
    array &$executed,
    RestoreTestSubjectSelector $selector,
    array $overrides = [],
): RestoreTestRunner {
    $executor = jobCannedRestoreTestExecutor($server, $executed, $overrides);
    [$rootTree] = recordingRootTree($executor);

    return new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $rootTree),
        new RestoreTreeRetention($executor, $rootTree),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        rootTree: $rootTree,
    );
}

/**
 * Create a stack application owning an excluded PERSISTENT bind.
 *
 * @return array{0: Application, 1: StorageItem}
 */
function excludedPersistentBindStackApplication(Server $server, Backup $backup, string $project): array
{
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => $project,
        'container_name' => $project,
        'compose_project' => $project,
        'compose_working_dir' => '/opt/'.$project,
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => $project.'-data',
        'mount_path' => '/srv/app-data',
        'host_path' => '/srv/'.$project.'-data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
    ]);

    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $backup->plan_id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => null,
    ]);

    return [$application, $item];
}

/**
 * Mark the shared fixture's PERSISTENT volume as excluded by the backup plan.
 */
function excludeFixturePersistentVolume(Backup $backup, Application $application): void
{
    $storageItem = StorageItem::where('application_id', $application->id)->sole();

    BackupPlanItem::factory()->create([
        'plan_id' => $backup->plan_id,
        'storage_item_id' => $storageItem->id,
        'classification_id' => $storageItem->classifications()->latest('id')->value('id'),
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => null,
    ]);
}

it('marks a stack unverifiable without restoring and still passes the run when another unit passed', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    [$stackApplication] = excludedPersistentBindStackApplication($server, $backup, 'excluded-stack');

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "excluded-stack\0/opt/excluded-stack",
                displayName: 'Excluded Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Application,
                key: 'app-'.$standaloneApplication->id,
                displayName: $standaloneApplication->displayName(),
                applications: collect([$standaloneApplication]),
                size: 512,
            ),
        ]));

    $executed = [];
    $runner = makeUnverifiableRestoreRunner($server, $executed, $mockSelector, [
        'snapshot_paths' => ['/var/lib/docker/volumes/jellyfin-db/_data'],
    ]);

    $runner->prepare($run);

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->sole();

    expect($runner->verifyNext($run))->toBeTrue();

    $stack->refresh();
    $stackChildren = VerificationRunApplication::where('verification_run_stack_id', $stack->id)->get();

    expect($stack->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($stack->error)->toContain('PERSISTENT path /srv/excluded-stack-data is excluded from this backup')
        ->and($stack->error)->toContain('Provide it as an excluded-mount source when deploying the restored stack.')
        ->and($stack->started_at)->not->toBeNull()
        ->and($stack->completed_at)->not->toBeNull();

    expect($stackChildren)->not->toBeEmpty();

    foreach ($stackChildren as $stackChild) {
        expect($stackChild->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
            ->and($stackChild->error)->toBeNull()
            ->and($stackChild->health_check)->toBeNull()
            ->and($stackChild->rto_seconds)->toBeNull()
            ->and($stackChild->failure_class)->toBeNull()
            ->and($stackChild->started_at)->not->toBeNull()
            ->and($stackChild->completed_at)->not->toBeNull();
    }

    $restoreCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'restic/restic') && str_contains($command, ' restore '),
    ));
    $composeCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker compose'),
    ));
    $scratchCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restore-test-'),
    ));

    expect($restoreCommands)->toBe([])
        ->and($composeCommands)->toBe([])
        ->and($scratchCommands)->toBe([]);

    expect($runner->verifyNext($run))->toBeFalse();

    $runner->finalize($run);
    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and($run->results['unverifiable'])->toBe(['Excluded Stack']);
});

it('fails a run whose every unit is unverifiable with the exact no-verifiable-units message', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    excludeFixturePersistentVolume($backup, $standaloneApplication);

    [$stackApplication] = excludedPersistentBindStackApplication($server, $backup, 'excluded-stack');

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "excluded-stack\0/opt/excluded-stack",
                displayName: 'Excluded Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Application,
                key: 'app-'.$standaloneApplication->id,
                displayName: $standaloneApplication->displayName(),
                applications: collect([$standaloneApplication]),
                size: 512,
            ),
        ]));

    $executed = [];
    $runner = makeUnverifiableRestoreRunner($server, $executed, $mockSelector, [
        'snapshot_paths' => ['/snap/other'],
    ]);

    $runner->prepare($run);

    expect($runner->verifyNext($run))->toBeTrue();
    expect($runner->verifyNext($run))->toBeFalse();

    $runner->finalize($run);
    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unverifiable')
        ->and($run->results['error'])->toBe('No verifiable units — every subject\'s PERSISTENT data is excluded from this backup')
        ->and($run->results['unverifiable'])->toContain('Excluded Stack')
        ->and($run->results['unverifiable'])->toContain($standaloneApplication->displayName());
});

it('marks a standalone application with an excluded PERSISTENT volume unverifiable', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    excludeFixturePersistentVolume($backup, $application);

    $child = VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed, [
        'snapshot_paths' => ['/snap/other'],
    ]);

    expect($runner->verifyNext($run))->toBeFalse();

    $child->refresh();

    expect($child->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($child->error)->toContain('PERSISTENT path /var/lib/docker/volumes/jellyfin-db/_data is excluded from this backup')
        ->and($child->error)->toContain('Provide it as an excluded-mount source when deploying the restored stack.')
        ->and($child->health_check)->toBeNull()
        ->and($child->rto_seconds)->toBeNull()
        ->and($child->failure_class)->toBeNull()
        ->and($child->started_at)->not->toBeNull()
        ->and($child->completed_at)->not->toBeNull();

    $restoreCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'restic/restic') && str_contains($command, ' restore '),
    ));
    $composeCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker compose'),
    ));

    expect($restoreCommands)->toBe([])
        ->and($composeCommands)->toBe([]);
});

/**
 * Build a stack application whose PERSISTENT data is NOT excluded, so the
 * unverifiable detector does not fire and the compose-capture check is reached.
 */
function composeCaptureStackApplication(Server $server, string $project, ?string $workingDir = null): Application
{
    $workingDir = $workingDir ?? '/opt/'.$project;

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => $project,
        'container_name' => $project,
        'compose_project' => $project,
        'compose_working_dir' => $workingDir,
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => $project.'-data',
        'mount_path' => '/srv/app-data',
        'host_path' => '/srv/'.$project.'-data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    return $application;
}

it('records a stack whose compose capture failed as unverifiable with the capture reason', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    $project = 'failed-stack';
    $workingDir = '/opt/failed-stack';

    $stackApplication = composeCaptureStackApplication($server, $project, $workingDir);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'files' => [],
                    'status' => 'failed',
                    'reason' => 'Failed to read compose file /artifacts/abc/docker-compose.yml: No such file or directory',
                ],
            ],
        ],
    ]);

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $project."\0".$workingDir,
                displayName: 'Failed Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Application,
                key: 'app-'.$standaloneApplication->id,
                displayName: $standaloneApplication->displayName(),
                applications: collect([$standaloneApplication]),
                size: 512,
            ),
        ]));

    $executed = [];
    $runner = makeUnverifiableRestoreRunner($server, $executed, $mockSelector, [
        'snapshot_paths' => ['/var/lib/docker/volumes/jellyfin-db/_data'],
    ]);

    $runner->prepare($run);

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->sole();

    expect($runner->verifyNext($run))->toBeTrue();

    $stack->refresh();
    $stackChildren = VerificationRunApplication::where('verification_run_stack_id', $stack->id)->get();

    expect($stack->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($stack->error)->toContain('Stack compose files were not captured for project '.$project.' working dir '.$workingDir)
        ->and($stack->error)->toContain('Failed to read compose file /artifacts/abc/docker-compose.yml: No such file or directory')
        ->and($stack->error)->toContain('The compose source is not on disk at backup time (for example Coolify Docker-Compose resource deployments keep it in Coolify\'s database) - verify this unit by deploying it with its compose files present on disk, or exclude it from verification.')
        ->and($stack->started_at)->not->toBeNull()
        ->and($stack->completed_at)->not->toBeNull();

    expect($stackChildren)->not->toBeEmpty();

    foreach ($stackChildren as $stackChild) {
        expect($stackChild->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
            ->and($stackChild->error)->toBeNull()
            ->and($stackChild->health_check)->toBeNull()
            ->and($stackChild->rto_seconds)->toBeNull()
            ->and($stackChild->failure_class)->toBeNull()
            ->and($stackChild->started_at)->not->toBeNull()
            ->and($stackChild->completed_at)->not->toBeNull();
    }

    $restoreCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'restic/restic') && str_contains($command, ' restore '),
    ));
    $composeCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker compose'),
    ));
    $scratchCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restore-test-'),
    ));

    expect($restoreCommands)->toBe([])
        ->and($composeCommands)->toBe([])
        ->and($scratchCommands)->toBe([]);

    expect($runner->verifyNext($run))->toBeFalse();

    $runner->finalize($run);
    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy');
});

it('records a stack with no compose entry as unverifiable with the generic capture reason', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    $project = 'absent-stack';
    $workingDir = '/opt/absent-stack';

    $stackApplication = composeCaptureStackApplication($server, $project, $workingDir);

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $project."\0".$workingDir,
                displayName: 'Absent Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
        ]));

    $executed = [];
    $runner = makeUnverifiableRestoreRunner($server, $executed, $mockSelector, [
        'snapshot_paths' => ['/var/lib/docker/volumes/jellyfin-db/_data'],
    ]);

    $runner->prepare($run);

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->sole();

    expect($runner->verifyNext($run))->toBeFalse();

    $stack->refresh();
    $stackChildren = VerificationRunApplication::where('verification_run_stack_id', $stack->id)->get();

    expect($stack->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($stack->error)->toContain('Stack compose files were not captured for project '.$project.' working dir '.$workingDir)
        ->and($stack->error)->toContain('The compose source is not on disk at backup time (for example Coolify Docker-Compose resource deployments keep it in Coolify\'s database) - verify this unit by deploying it with its compose files present on disk, or exclude it from verification.');

    foreach ($stackChildren as $stackChild) {
        expect($stackChild->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE);
    }

    $restoreCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'restic/restic') && str_contains($command, ' restore '),
    ));
    $composeCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker compose'),
    ));

    expect($restoreCommands)->toBe([])
        ->and($composeCommands)->toBe([]);
});

it('does not mark a stack with a verified compose entry and proceeds through the existing flow', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    $project = 'verified-stack';
    $workingDir = '/opt/verified-stack';

    $stackApplication = composeCaptureStackApplication($server, $project, $workingDir);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $project."\0".$workingDir,
                displayName: 'Verified Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')->once()->andReturn([
        'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-'.$project,
        'deploy_path' => '/tmp/deploy',
        'compose_dir' => '/tmp/compose',
        'services' => [['name' => 'web', 'image' => 'nginx:latest', 'engine' => null]],
        'volumes' => [],
        'databases' => [],
        'env' => null,
    ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->zeroOrMoreTimes()->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andReturn([
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 10,
        'services' => ['web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0]],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ]);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->once()->andReturn([
        'composeYaml' => ['/tmp/compose.yml' => 'version: "3"'],
        'bindMap' => [],
        'images' => ['web' => 'nginx:latest'],
        'volumes' => [],
        'envPath' => null,
        'databases' => [],
        'projectName' => $project,
        'workingDir' => $workingDir,
    ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => ['/srv/'.$project.'-data'],
    ]);
    [$rootTree] = recordingRootTree($executor);

    $runner = new RestoreTestRunner(
        executor: $executor,
        resticRepository: new ResticRepository,
        resticWrapper: new ResticWrapper($executor),
        safetyChecker: new RestoreSafetyChecker,
        scratchSweeper: new ScratchRetentionSweeper($executor, $rootTree),
        retention: new RestoreTreeRetention($executor, $rootTree),
        audit: app(AuditLogger::class),
        scoreCalculator: makeCalculator(),
        subjectSelector: $mockSelector,
        rootTree: $rootTree,
        stackProjectBuilder: $fakeProjectBuilder,
        stackDatabaseBooter: $fakeDatabaseBooter,
        stackRestoreTester: $fakeRestoreTester,
        stackProjectInputs: $fakeProjectInputs,
    );

    $runner->prepare($run);

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->sole();

    expect($runner->verifyNext($run))->toBeFalse();

    $stack->refresh();

    expect($stack->status)->not->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::PASSED);
});

it('records a stack whose built image no longer matches as unverifiable', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $standaloneApplication, $run] = createRestoreTestFixtures();

    $project = 'verified-stack';
    $workingDir = '/opt/verified-stack';

    $stackApplication = composeCaptureStackApplication($server, $project, $workingDir);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'verified',
                ],
            ],
            'images' => [
                [
                    'compose_project' => $project,
                    'compose_working_dir' => $workingDir,
                    'compose_service' => 'web',
                    'image' => 'myapp-web:latest',
                    'image_id' => 'sha256:'.str_repeat('a', 64),
                ],
            ],
        ],
    ]);

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->once()
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $project."\0".$workingDir,
                displayName: 'Verified Stack',
                applications: collect([$stackApplication]),
                size: 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')->once()->andReturn([
        'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-'.$project,
        'deploy_path' => '/tmp/deploy',
        'compose_dir' => '/tmp/compose',
        'services' => [['name' => 'web', 'image' => 'myapp-web:latest', 'engine' => null]],
        'volumes' => [],
        'databases' => [],
        'env' => null,
    ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->zeroOrMoreTimes()->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andThrow(new BuiltImageFidelityException(
        'Built image myapp-web:latest on the source host no longer matches this backup (backup-time image id sha256:'.str_repeat('a', 64).') - the image was rebuilt or removed since the backup; push the image to a registry to make restores verifiable.'
    ));

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->once()->andReturn([
        'composeYaml' => ['/tmp/compose.yml' => 'version: "3"'],
        'bindMap' => [],
        'images' => ['web' => 'myapp-web:latest'],
        'volumes' => [],
        'envPath' => null,
        'databases' => [],
        'projectName' => $project,
        'workingDir' => $workingDir,
    ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => ['/srv/'.$project.'-data'],
    ]);
    [$rootTree] = recordingRootTree($executor);

    $runner = new RestoreTestRunner(
        executor: $executor,
        resticRepository: new ResticRepository,
        resticWrapper: new ResticWrapper($executor),
        safetyChecker: new RestoreSafetyChecker,
        scratchSweeper: new ScratchRetentionSweeper($executor, $rootTree),
        retention: new RestoreTreeRetention($executor, $rootTree),
        audit: app(AuditLogger::class),
        scoreCalculator: makeCalculator(),
        subjectSelector: $mockSelector,
        rootTree: $rootTree,
        stackProjectBuilder: $fakeProjectBuilder,
        stackDatabaseBooter: $fakeDatabaseBooter,
        stackRestoreTester: $fakeRestoreTester,
        stackProjectInputs: $fakeProjectInputs,
    );

    $runner->prepare($run);

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->sole();

    expect($runner->verifyNext($run))->toBeFalse();

    $stack->refresh();

    expect($stack->status)->toBe(VerificationRunApplicationStatus::UNVERIFIABLE)
        ->and($stack->error)->toContain('no longer matches this backup');

    $composeCommands = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'docker compose'),
    ));
    expect($composeCommands)->toBe([]);
});
