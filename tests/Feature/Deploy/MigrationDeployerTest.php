<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\MountType;
use App\Enums\RestoreStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\Deploy\DatabaseImporter;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Deploy\DeploymentPlanner;
use App\Services\Deploy\MigrationDeployer;
use App\Services\RemoteContainerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Mockery;
use RuntimeException;

uses(RefreshDatabase::class);

/**
 * Recording executor that captures all execute calls for verification
 */
class DeployRecordingExecutor implements ServerExecutor
{
    /** @var array<array{server: Server, command: string, timeout: int|null, result: CommandResult}> */
    public array $executed = [];

    /** @var array<CommandResult> */
    public array $responses = [];

    public function __construct(
        array $responses = [],
    ) {
        $this->responses = $responses;
    }

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $response = array_shift($this->responses) ?? new CommandResult(0, '', '');

        $this->executed[] = [
            'server' => $server,
            'command' => $command,
            'timeout' => $timeoutSeconds,
            'result' => $response,
        ];

        return $response;
    }

    public function disconnect(Server $server): void {}
}

/**
 * Create a standard restore for testing
 */
function createTestRestore(User $user, Server $sourceServer, Server $targetServer, Backup $backup): Restore
{
    return Restore::factory()->create([
        'server_id' => $sourceServer->id,
        'backup_id' => $backup->id,
        'target_server_id' => $targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
        'deploy_after_restore' => true,
    ]);
}

/**
 * Set up compose file responses on executor
 */
function setupComposeResponses(DeployRecordingExecutor $executor): void
{
    $executor->responses = [
        new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
        new CommandResult(0, "FOO=bar\n", ''),
    ];
}

/**
 * Create a deployer with all stage services mocked for success
 */
function createSuccessfulDeployer(DeployRecordingExecutor $executor): array
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, '', ''));
    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    $deployer = new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );

    return [
        'deployer' => $deployer,
        'bundleExecutor' => $bundleExecutor,
        'importerExecutor' => $importerExecutor,
        'launcherExecutor' => $launcherExecutor,
        'probe' => $probe,
    ];
}

/**
 * Create a deployer with probe that fails on pull phase
 */
function createDeployerWithFailingPull(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    // Specific mock for docker logs --tail must come FIRST
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, "error line 1\n-e PASSWORD=supersecret123\n", ''));
    // General mock for other execute calls
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturnUsing(function ($server, $containerName, $cmd, $options) {
        if (str_contains($containerName, 'stratum-deploy-pull-')) {
            return new ContainerPollResult(
                timed_out: false, exit_code: 1, health_status: 'exited', state: ['running' => false, 'exit_code' => 1, 'health' => null]
            );
        }

        return new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        );
    });
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where the importer throws during DUMPS phase
 */
function createDeployerWithFailingImporter(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andThrow(new RuntimeException('import failed: connection refused'));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where launcher up throws during START phase
 */
function createDeployerWithFailingUp(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, "error line 1\n", ''));
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturnUsing(function ($server, $containerName, $cmd, $options) {
        if (str_contains($containerName, 'stratum-deploy-up-')) {
            return new ContainerPollResult(
                timed_out: false, exit_code: 1, health_status: 'exited', state: ['running' => false, 'exit_code' => 1, 'health' => null]
            );
        }

        return new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        );
    });
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where bundle stage throws during VOLUMES phase
 */
function createDeployerWithFailingStage(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andThrow(new RuntimeException('stage failed: volume not found'));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where importer fails during DUMPS phase (after starting containers)
 * Uses mocked importer that throws immediately, and DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingImporterReal(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    // Use mocked importer that throws on any execute (simulates failure during import)
    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andThrow(new RuntimeException('import failed: connection refused'));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    // Use DeployRecordingExecutor for launcher to capture down command
    // Set up responses for launcher commands
    $executor->responses = array_merge($executor->responses ?? [], [
        // assertNotRunning: ps -q returns empty
        new CommandResult(0, '', ''),
        // pull: not called in this test (probe mocked)
        // down: called on failure
        new CommandResult(0, '', ''),
        // docker logs --tail
        new CommandResult(0, '', ''),
    ]);

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($executor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where assertNotRunning fails (foreign stack running)
 * Uses real ComposeStackLauncher with DeployRecordingExecutor that returns running containers
 */
function createDeployerWithAssertNotRunningFailure(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    // Use DeployRecordingExecutor for launcher
    // assertNotRunning returns container IDs (non-empty) -> throws
    $executor->responses = array_merge($executor->responses ?? [], [
        // assertNotRunning: ps -q returns container IDs
        new CommandResult(0, 'container123\n', ''),
        // docker logs --tail (called in catch block for error logging)
        new CommandResult(0, '', ''),
    ]);

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($executor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where launcher down throws a transport exception
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingDown(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    // Importer starts container then fails on import
    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
        // startService: docker compose up -d db
        if (str_contains($cmd, 'up -d')) {
            return new CommandResult(0, '', '');
        }
        // waitForReady: pg_isready - return success
        if (str_contains($cmd, 'pg_isready')) {
            return new CommandResult(0, '', '');
        }
        // assertTargetEmpty: count tables
        if (str_contains($cmd, 'count(*)')) {
            return new CommandResult(0, '0', '');
        }
        // importDump: pg_restore - this fails
        if (str_contains($cmd, 'pg_restore')) {
            throw new RuntimeException('import failed: connection refused');
        }

        return new CommandResult(0, '', '');
    });
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    // Use DeployRecordingExecutor for launcher - but we need to make down throw
    // We'll use a mock for the launcher executor that throws on down
    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'ps -q');
    })->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'docker logs --tail');
    })->andReturn(new CommandResult(0, '', ''));
    // down throws a transport exception
    $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
        return str_contains($cmd, 'down') && ! str_contains($cmd, 'ps -q');
    })->andThrow(new RuntimeException('transport failure: connection reset'));
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where importer fails on readiness timeout (after starting container)
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingReadiness(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
        // startService: docker compose up -d db
        if (str_contains($cmd, 'up -d')) {
            return new CommandResult(0, '', '');
        }
        // waitForReady: pg_isready - always fails (readiness timeout)
        if (str_contains($cmd, 'pg_isready')) {
            return new CommandResult(1, '', 'connection refused');
        }

        return new CommandResult(0, '', '');
    });
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    // Use DeployRecordingExecutor for launcher to capture down command
    $executor->responses = array_merge($executor->responses ?? [], [
        // assertNotRunning: ps -q returns empty
        new CommandResult(0, '', ''),
        // down: called on failure
        new CommandResult(0, '', ''),
        // docker logs --tail
        new CommandResult(0, '', ''),
    ]);

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($executor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a deployer where importer fails on empty-target guard (after starting container)
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingEmptyTarget(DeployRecordingExecutor $executor): MigrationDeployer
{
    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
        // startService: docker compose up -d db
        if (str_contains($cmd, 'up -d')) {
            return new CommandResult(0, '', '');
        }
        // waitForReady: pg_isready - return success
        if (str_contains($cmd, 'pg_isready')) {
            return new CommandResult(0, '', '');
        }
        // assertTargetEmpty: count tables - returns count > 0
        if (str_contains($cmd, 'count(*)')) {
            return new CommandResult(0, '5', '');
        }

        return new CommandResult(0, '', '');
    });
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    // Use DeployRecordingExecutor for launcher to capture down command
    $executor->responses = array_merge($executor->responses ?? [], [
        // assertNotRunning: ps -q returns empty
        new CommandResult(0, '', ''),
        // down: called on failure
        new CommandResult(0, '', ''),
        // docker logs --tail
        new CommandResult(0, '', ''),
    ]);

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturn(null);

    $launcher = new ComposeStackLauncher($executor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->sourceServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Source Server']);
    $this->targetServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Target Server']);

    $this->destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);

    $this->backup = Backup::factory()->create([
        'server_id' => $this->sourceServer->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);
});

afterEach(function (): void {
    Mockery::close();
});

describe('MigrationDeployer::deploy - no-op guards', function (): void {
    it('returns early when deploy_after_restore is false', function (): void {
        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $restore->deploy_after_restore = false;
        $restore->save();

        $deployer->deploy($restore);

        expect($executor->executed)->toBeEmpty();
    });

    it('returns early when restore status is not COMPLETED', function (): void {
        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $restore->status = RestoreStatus::RUNNING;
        $restore->save();

        $deployer->deploy($restore);

        expect($executor->executed)->toBeEmpty();
    });

    it('returns early when target_server_id is null', function (): void {
        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $restore->target_server_id = null;
        $restore->save();

        $deployer->deploy($restore);

        expect($executor->executed)->toBeEmpty();
    });

    it('records whole-run failure when target server relation resolves to null', function (): void {
        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $ghostServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Ghost Server']);
        $restore = createTestRestore($this->user, $this->sourceServer, $ghostServer, $this->backup);
        $ghostServer->delete();

        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('target server no longer exists');
    });
});

describe('MigrationDeployer::deploy - deployRoot resolution', function (): void {
    it('uses deploy.base_dir config when set', function (): void {
        Config::set('deploy.base_dir', '/custom/deploy/root');

        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $homeLookup = collect($executor->executed)
            ->first(fn ($call) => str_contains($call['command'], 'printf %s "$HOME"'));
        expect($homeLookup)->toBeNull();
    });

    it('runs printf %s "$HOME" when deploy.base_dir is empty', function (): void {
        Config::set('deploy.base_dir', '');

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, '/home/stratum', ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $homeLookup = collect($executor->executed)
            ->first(fn ($call) => str_contains($call['command'], 'printf %s "$HOME"'));
        expect($homeLookup)->not->toBeNull();
        expect($homeLookup['command'])->toBe('printf %s "$HOME"');
    });

    it('records whole-run failure when $HOME lookup returns empty', function (): void {
        Config::set('deploy.base_dir', '');

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, '', ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('cannot resolve the target home directory');
    });

    it('records whole-run failure when $HOME lookup command fails', function (): void {
        Config::set('deploy.base_dir', '');

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(1, '', 'command failed'),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('cannot resolve the target home directory');
    });
});

describe('MigrationDeployer::deploy - compose file reading', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
    });

    it('reads all compose files from manifest and builds path => contents map', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $catCalls = collect($executor->executed)
            ->filter(fn ($call) => str_starts_with($call['command'], 'cat '))
            ->values();
        expect($catCalls)->toHaveCount(2);
        expect($catCalls[0]['command'])->toContain('/opt/web/docker-compose.yml');
        expect($catCalls[1]['command'])->toContain('/opt/web/.env');
    });

    it('skips manifest entries with status failed', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'failed-app',
                        'working_dir' => '/opt/failed',
                        'files' => ['/opt/failed/docker-compose.yml'],
                        'status' => 'failed',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $catCalls = collect($executor->executed)
            ->filter(fn ($call) => str_starts_with($call['command'], 'cat '))
            ->values();
        expect($catCalls)->toHaveCount(1);
        expect($catCalls[0]['command'])->toContain('/opt/web/docker-compose.yml');
    });

    it('records whole-run failure when a restored compose file is missing', function (): void {
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(1, '', 'No such file'),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('restored compose file missing');
    });
});

describe('MigrationDeployer::deploy - project phases and deployment rows', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('records phases volumes->images->dumps->start in order and finishes SUCCEEDED with completed_at', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->completed_at)->not->toBeNull();
        expect($deployment->error)->toBeNull();
        expect($deployment->log_tail)->toBeNull();
        expect($deployment->phase)->toBe(DeploymentPhase::START);
    });

    it('one project throwing leaves the other SUCCEEDED and no exception escapes', function (): void {
        // Add second project to manifest
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'api-service',
                        'working_dir' => '/opt/api',
                        'files' => ['/opt/api/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
            new CommandResult(0, "services:\n  api:\n    image: my-api\n", ''),
        ];

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $probe = Mockery::mock(RemoteContainerProbe::class);
        $callCount = 0;
        $probe->shouldReceive('runAndPoll')->andReturnUsing(function () use (&$callCount) {
            $callCount++;
            if ($callCount >= 3) { // Third call is api-service pull
                return new ContainerPollResult(
                    timed_out: false, exit_code: 1, health_status: 'exited', state: ['running' => false, 'exit_code' => 1, 'health' => null]
                );
            }

            return new ContainerPollResult(
                timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
            );
        });
        $probe->shouldReceive('cleanupContainer')->andReturn(null);
        // Specific mock for docker logs --tail must come FIRST
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, "error line 1\n-e PASSWORD=secret\n", ''));
        // General mock for other execute calls (assertNotRunning, down, etc.)
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $webApp = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        $apiService = Deployment::where('restore_id', $restore->getKey())->where('project', 'api-service')->first();

        expect($webApp->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($apiService->status)->toBe(DeploymentStatus::FAILED);
        // Scrubbed credentials should be in log_tail, not error (error is generic exception message)
        expect($apiService->log_tail)->not->toContain('secret');
        expect($apiService->log_tail)->toContain('***');
    });

    it('second run skips SUCCEEDED rows and calls no stage for them', function (): void {
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::SUCCEEDED,
            'deploy_path' => '/mnt/deploy/stratum-'.$this->targetServer->id.'-web-app',
            'completed_at' => now(),
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $setup = createSuccessfulDeployer($executor);
        // Override to ensure no calls for skipped project
        $setup['bundleExecutor']->shouldNotReceive('execute');
        $setup['importerExecutor']->shouldNotReceive('execute');
        $setup['launcherExecutor']->shouldNotReceive('execute');
        $setup['probe']->shouldNotReceive('runAndPoll');
        $setup['probe']->shouldNotReceive('cleanupContainer');
        $deployer = $setup['deployer'];

        $deployer->deploy($restore);
    });

    it('a row carrying started_at from previous attempt runs down before assertNotRunning', function (): void {
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::RUNNING,
            'phase' => DeploymentPhase::DUMPS, // Phase where containers were actually started
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $callOrder = [];

        // Track bundle stage calls
        $bundleExecutor->shouldReceive('execute')->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'stage';

            return new CommandResult(0, '', '');
        });
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);

        // Match down command (contains project slug and 'down')
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) use (&$callOrder, $slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'down');
        })->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'down';

            return new CommandResult(0, '', '');
        });

        // Match ps -q command (contains project slug and 'ps -q')
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) use (&$callOrder, $slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'ps -q');
        })->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'assertNotRunning';

            return new CommandResult(0, '', '');
        });

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);

        // Verify order: down -> assertNotRunning -> first stage
        $downIndex = array_search('down', $callOrder);
        $assertIndex = array_search('assertNotRunning', $callOrder);
        $firstStageIndex = array_search('stage', $callOrder);
        expect($downIndex)->toBeLessThan($assertIndex);
        expect($assertIndex)->toBeLessThan($firstStageIndex);
    });

    it('a fresh PENDING row never runs down', function (): void {
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::PENDING,
            'deploy_path' => '/mnt/deploy/'.$slug,
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldNotReceive('execute')->withArgs(function ($server, $cmd) use ($slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'down');
        });
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) use ($slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);
    });

    it('down failure does not stop the retry', function (): void {
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::RUNNING,
            'phase' => DeploymentPhase::DUMPS, // Phase where containers were actually started
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) use ($slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'down');
        })->andThrow(new RuntimeException('down failed'));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) use ($slug) {
            return str_contains($cmd, $slug) && str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
    });
});

describe('MigrationDeployer::deploy - error handling', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('a failed row\'s error is the scrubbed tail and never contains a password', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingPull($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        // Scrubbed credentials are in log_tail (from launcher->lastLogTail()), not in error (from exception message)
        expect($deployment->log_tail)->not->toContain('supersecret123');
        expect($deployment->log_tail)->toContain('***');
        expect($deployment->error)->not->toContain('supersecret123');
    });

    it('completed_at is set on failure', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingPull($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->completed_at)->not->toBeNull();
    });

    it('pull failure persists phase IMAGES', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingPull($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::IMAGES);
        expect($deployment->completed_at)->not->toBeNull();
    });

    it('importer failure persists phase DUMPS', function (): void {
        // Add a database to the manifest so importer runs
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        // Need 3 cat responses: docker-compose.yml, .env, and the override file for volumes
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
            new CommandResult(0, "version: '3.8'\nservices:\n  db:\n    volumes:\n      - db-data:/var/lib/postgresql/data\n", ''),
        ];
        $deployer = createDeployerWithFailingImporter($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->completed_at)->not->toBeNull();
    });

    it('launcher up failure persists phase START', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingUp($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);
        expect($deployment->completed_at)->not->toBeNull();
    });

    it('bundle stage failure persists phase VOLUMES', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingStage($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::VOLUMES);
        expect($deployment->completed_at)->not->toBeNull();
    });

    it('one project planning error yields FAILED row with phase null while sibling project reaches SUCCEEDED', function (): void {
        // Add second project to manifest - one with external volume (planning error), one valid
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'api-service',
                        'working_dir' => '/opt/api',
                        'files' => ['/opt/api/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $webApp = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        $apiApp = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'api-service',
            'image' => 'nginx:latest',
        ]);

        // api-service has external volume
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $apiApp->id,
            'docker_volume_name' => 'api_db_data',
            'mount_path' => '/var/lib/data',
            'mount_type' => MountType::VOLUME,
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n", ''),
            new CommandResult(0, "services:\n  api:\n    image: nginx\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: api_db_data\n    external: true\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // web-app should succeed
        $webAppDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($webAppDeployment)->not->toBeNull();
        expect($webAppDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($webAppDeployment->phase)->toBe(DeploymentPhase::START);

        // api-service should have FAILED with phase null and redacted error
        $apiDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'api-service')->first();
        expect($apiDeployment)->not->toBeNull();
        expect($apiDeployment->status)->toBe(DeploymentStatus::FAILED);
        expect($apiDeployment->phase)->toBeNull();
        expect($apiDeployment->error)->not->toBeNull();
        expect($apiDeployment->error)->toContain('external');
    });

    it('missing restored compose file yields durable FAILED row with project __deployment__ and no exception escapes', function (): void {
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(1, '', 'No such file'),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('restored compose file missing');
    });

    it('unresolvable home directory yields durable FAILED row with project __deployment__', function (): void {
        Config::set('deploy.base_dir', '');

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, '', ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('cannot resolve the target home directory');
    });

    it('null target server yields durable FAILED row with project __deployment__', function (): void {
        $executor = new DeployRecordingExecutor;
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $ghostServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Ghost Server']);
        $restore = createTestRestore($this->user, $this->sourceServer, $ghostServer, $this->backup);
        $ghostServer->delete();

        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('target server no longer exists');
    });

    it('planner throw with credential pattern yields durable FAILED row with project __deployment__ and redacted error', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        // Create a deployer with a mock planner that throws an exception containing credentials
        $mockPlanner = Mockery::mock(DeploymentPlanner::class);
        $mockPlanner->shouldReceive('build')
            ->andThrow(new RuntimeException('planning failed -e PASSWORD=secret123'));

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);
        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $mockPlanner,
            $bundle,
            $importer,
            $launcher
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should create a FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('PASSWORD=***');
        expect($deployment->error)->not->toContain('secret123');
    });
});

describe('MigrationDeployer::deploy - cleanup on failure (ADR-0005)', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('DUMPS-phase import failure issues docker compose down without -v before marking FAILED', function (): void {
        // Add a database to the manifest so importer runs
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        // Need 2 cat responses for compose files (docker-compose.yml, .env)
        // Launcher responses (assertNotRunning ps-q, down, logs) are added by test helper
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $deployer = createDeployerWithFailingImporterReal($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->completed_at)->not->toBeNull();
        // Error should be the import error, not a cleanup error
        expect($deployment->error)->toContain('import failed: connection refused');
        expect($deployment->error)->not->toContain('transport failure');

        // Verify down command was issued without -v (i.e., not "down -v")
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'web-app') && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toHaveCount(1);
        // Check for "down -v" (with space before -v) to avoid false positive from "docker run -v"
        expect($downCalls[0]['command'])->not->toContain('down -v');
        expect($downCalls[0]['command'])->toContain('web-app');
    });

    it('DUMPS-phase readiness timeout issues docker compose down without -v before marking FAILED', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        // Need 2 cat responses for compose files (docker-compose.yml, .env)
        // Launcher responses (assertNotRunning ps-q, down, logs) are added by test helper
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $deployer = createDeployerWithFailingReadiness($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        // Error should be the readiness error
        expect($deployment->error)->toContain('did not become ready');

        // Verify down command was issued without -v
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'web-app') && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toHaveCount(1);
        expect($downCalls[0]['command'])->not->toContain('down -v');
    });

    it('DUMPS-phase empty-target guard failure issues docker compose down without -v before marking FAILED', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        // Need 2 cat responses for compose files (docker-compose.yml, .env)
        // Launcher responses (assertNotRunning ps-q, down, logs) are added by test helper
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $deployer = createDeployerWithFailingEmptyTarget($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        // Error should be the empty-target error
        expect($deployment->error)->toContain('already contains tables');

        // Verify down command was issued without -v
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'web-app') && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toHaveCount(1);
        expect($downCalls[0]['command'])->not->toContain('down -v');
    });

    it('VOLUMES-phase failure before any container start issues NO down command', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingStage($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::VOLUMES);

        // Verify NO down command was issued
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'web-app') && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();
    });

    it('assertNotRunning failure (foreign stack) issues NO down command', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithAssertNotRunningFailure($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        // Phase is null because assertNotRunning fails BEFORE phase is set to VOLUMES
        expect($deployment->phase)->toBeNull();
        // started_at must be null because assertNotRunning runs before the RUNNING/started_at write
        expect($deployment->started_at)->toBeNull();

        // Verify NO down command was issued
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'web-app') && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();
    });

    it('down throwing transport exception preserves original stage error', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        // Need 2 cat responses for compose files (docker-compose.yml, .env)
        // Launcher responses (assertNotRunning ps-q, down, logs) are added by test helper
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $deployer = createDeployerWithFailingDown($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        // Error should be the original import error, not the transport failure
        expect($deployment->error)->toContain('import failed: connection refused');
        expect($deployment->error)->not->toContain('transport failure');
        expect($deployment->error)->not->toContain('connection reset');
    });

    it('retry clears database service volumes before second import attempt', function (): void {
        // Set up manifest with database and compose files that declare a named volume for db
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        // Compose file with named volume for db service (no explicit name:)
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n";

        // Use DeployRecordingExecutor for the main executor to capture all commands
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // First attempt: cat compose files (2) - no started_at, so no cleanupDatabaseVolumes
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cleanupDatabaseVolumes volume rm (1)
            new CommandResult(0, '', ''),
        ];

        // Create a deployer where importer fails on first call but succeeds on retry
        $pgRestoreCallCount = 0;
        $countTablesCallCount = 0;
        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$pgRestoreCallCount, &$countTablesCallCount) {
            // startService: docker compose up -d db
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            // waitForReady: pg_isready
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            // assertTargetEmpty: count tables - both attempts see empty target (0)
            // because on retry, the volume is cleared
            if (str_contains($cmd, 'count(*)')) {
                $countTablesCallCount++;

                return new CommandResult(0, '0', '');
            }
            // importDump: pg_restore
            if (str_contains($cmd, 'pg_restore')) {
                $pgRestoreCallCount++;
                // First attempt fails, retry succeeds
                if ($pgRestoreCallCount === 1) {
                    throw new RuntimeException('import failed: connection refused');
                }

                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        // Use Mockery mock for launcher executor
        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));
        // assertNotRunning: ps -q returns empty
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        // down command
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        // volume rm command for database volume
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'volume rm');
        })->andReturn(new CommandResult(0, '', ''));

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        // Create deployment row WITHOUT started_at to simulate fresh first deploy
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::PENDING,
            'phase' => DeploymentPhase::VOLUMES,
            'deploy_path' => '/mnt/deploy/'.$slug,
            // No started_at - this is a fresh deploy
        ]);

        // First deploy attempt - fails during DUMPS (pg_restore fails)
        $deployer->deploy($restore);

        // Verify first attempt failed
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->error)->toContain('import failed: connection refused');
        // First deploy should have set started_at
        expect($deployment->started_at)->not->toBeNull();

        // Second deploy attempt (retry) - should succeed and clean up volumes
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);

        // Verify database volume cleanup commands were executed on retry
        // The volume name should be <slug>_db-data = stratum-<targetId>-<restoreId>-web-app_db-data
        $expectedVolumeName = $slug.'_db-data';
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm') && str_contains($call['command'], $expectedVolumeName))
            ->values()
            ->all(); // Convert to array
        expect(count($volumeRmCalls))->toBe(1);
        $cmd = $volumeRmCalls[0]['command'];
        $needle = "docker volume rm '".$expectedVolumeName."'";
        if (! str_contains($cmd, $needle)) {
            throw new Exception('Command does not contain expected needle');
        }

        // Verify bind-mounted data directories were NOT removed (move=false binds are reset but not removed)
        // The test only asserts that volume rm targets the correct named volume, not bind mounts
    });

    it('retry clears database service volume with explicit name: override from compose', function (): void {
        // Set up manifest with database and compose files that declare a named volume with explicit name:
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        // Compose file with named volume for db service WITH explicit name: override
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n    name: web-app_db_data\n";

        // Use DeployRecordingExecutor for the main executor to capture all commands
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // First attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cleanupDatabaseVolumes volume rm (1) - should use explicit name
            new CommandResult(0, '', ''),
        ];

        // Create a deployer where importer fails on first call but succeeds on retry
        $pgRestoreCallCount = 0;
        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$pgRestoreCallCount) {
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'count(*)')) {
                return new CommandResult(0, '0', '');
            }
            if (str_contains($cmd, 'pg_restore')) {
                $pgRestoreCallCount++;
                if ($pgRestoreCallCount === 1) {
                    throw new RuntimeException('import failed: connection refused');
                }

                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'volume rm');
        })->andReturn(new CommandResult(0, '', ''));

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::PENDING,
            'phase' => DeploymentPhase::VOLUMES,
            'deploy_path' => '/mnt/deploy/'.$slug,
        ]);

        // First deploy attempt - fails during DUMPS
        $deployer->deploy($restore);

        // Second deploy attempt (retry) - should succeed and clean up volumes using explicit name
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // Verify database volume cleanup used the explicit name 'web-app_db_data', NOT <slug>_db-data
        $expectedExplicitName = 'web-app_db_data';
        $wrongSlugName = $slug.'_db-data';
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(1);
        $cmd = $volumeRmCalls[0]['command'];
        expect($cmd)->toContain("docker volume rm '{$expectedExplicitName}'");
        expect($cmd)->not->toContain("docker volume rm '{$wrongSlugName}'");
    });

    it('retry skips external: true database volumes and issues no volume rm for them', function (): void {
        // Set up manifest with database and compose files that declare an external volume
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        // Compose file with external named volume for db service
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n    external: true\n";

        // Use DeployRecordingExecutor for the main executor to capture all commands
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // First attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // No volume rm expected for external volume
        ];

        // Create a deployer where importer fails on first call but succeeds on retry
        $pgRestoreCallCount = 0;
        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$pgRestoreCallCount) {
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'count(*)')) {
                return new CommandResult(0, '0', '');
            }
            if (str_contains($cmd, 'pg_restore')) {
                $pgRestoreCallCount++;
                if ($pgRestoreCallCount === 1) {
                    throw new RuntimeException('import failed: connection refused');
                }

                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::PENDING,
            'phase' => DeploymentPhase::VOLUMES,
            'deploy_path' => '/mnt/deploy/'.$slug,
        ]);

        // First deploy attempt - fails during DUMPS
        $deployer->deploy($restore);

        // Second deploy attempt (retry) - should succeed, NO volume rm for external volume
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // Verify NO volume rm command was issued for the external volume
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(0);
    });
});

describe('MigrationDeployer::deploy - retry ownership and assertNotRunning guard', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('page-retry state (PENDING with started_at and phase DUMPS) runs down and cleanupDatabaseVolumes before second import', function (): void {
        // This test simulates the exact state after the migrate page's retryDeployment():
        // - status: PENDING (reset by page retry)
        // - phase: DUMPS (preserved by page retry because started_at was set)
        // - started_at: set (preserved by page retry)
        // - This should trigger down() and cleanupDatabaseVolumes() before the second DUMPS import

        // Add database to manifest so DUMPS phase runs
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        // Compose file with named volume for db service (no explicit name:)
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n";

        // Use DeployRecordingExecutor for the MAIN executor (compose file reads)
        // AND for the LAUNCHER executor (to capture down, volume rm, ps -q)
        // Provide enough responses for all expected calls
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // Compose file reads (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // First deploy attempt:
            // assertNotRunning ps -q (first call - before retry cleanup down)
            new CommandResult(0, '', ''),
            // down command (retry cleanup)
            new CommandResult(0, '', ''),
            // cleanupDatabaseVolumes: docker volume rm
            new CommandResult(0, '', ''),
            // assertNotRunning ps - q (second call - after retry cleanup, before DUMPS)
            new CommandResult(0, '', ''),
            // failure cleanup down (in catch block after DUMPS failure)
            new CommandResult(0, '', ''),
            // docker logs --tail (for failure logging)
            new CommandResult(0, '', ''),
            // Second deploy attempt (retry after failure):
            // assertNotRunning ps -q (before retry cleanup down)
            new CommandResult(0, '', ''),
            // down command (retry cleanup on second attempt)
            new CommandResult(0, '', ''),
            // cleanupDatabaseVolumes: docker volume rm (second attempt)
            new CommandResult(0, '', ''),
            // assertNotRunning ps -q (after retry cleanup, before DUMPS)
            new CommandResult(0, '', ''),
            // docker logs --tail (for success)
            new CommandResult(0, '', ''),
        ];

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importCallCount = 0;
        $countTablesCallCount = 0;
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$importCallCount, &$countTablesCallCount) {
            // startService: docker compose up -d db
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            // waitForReady: pg_isready
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            // assertTargetEmpty: count tables - should be 0 on second attempt because volume was cleared
            if (str_contains($cmd, 'count(*)')) {
                $countTablesCallCount++;

                return new CommandResult(0, '0', '');
            }
            // importDump: pg_restore
            if (str_contains($cmd, 'pg_restore')) {
                $importCallCount++;
                if ($importCallCount === 1) {
                    throw new RuntimeException('import failed: connection refused');
                }

                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        // Use the SAME executor for launcher to capture down, volume rm, ps -q
        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($executor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        // Create deployment row in PAGE-RETRY STATE:
        // - status: PENDING (page reset it)
        // - phase: DUMPS (page preserved it because started_at was set)
        // - started_at: set (page preserved it)
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::PENDING,    // Page retry sets this
            'phase' => DeploymentPhase::DUMPS,        // Page preserved this (started_at was set)
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),         // Page preserved this
        ]);

        // First deploy call - this is the retry after page reset
        // It should run down(), cleanupDatabaseVolumes(), then proceed to DUMPS
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // First attempt should fail (importer throws)
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->error)->toContain('import failed: connection refused');

        // Second deploy call - retry after failure
        // This should succeed and the empty-target guard should see count 0
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);

        // KEY ASSERTIONS:
        // 1. The FIRST down (retry cleanup) runs BEFORE the SECOND assertNotRunning
        // This proves the retry cleanup runs before the second assertNotRunning on the first attempt
        $firstDownIndex = null;
        $secondPsqIndex = null;
        $psqCount = 0;
        foreach ($executor->executed as $index => $call) {
            if (str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q')) {
                if ($firstDownIndex === null) {
                    $firstDownIndex = $index;
                }
            }
            if (str_contains($call['command'], $slug) && str_contains($call['command'], 'ps -q')) {
                $psqCount++;
                // Track the second ps - q call
                if ($psqCount === 2) {
                    $secondPsqIndex = $index;
                }
            }
        }
        expect($firstDownIndex)->not->toBeNull();
        expect($secondPsqIndex)->not->toBeNull();
        expect($firstDownIndex)->toBeLessThan($secondPsqIndex); // First down runs before second assertNotRunning

        // Verify cleanupDatabaseVolumes (volume rm) was issued at least once (the first retry cleanup)
        $expectedVolumeName = $slug.'_db-data';
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm') && str_contains($call['command'], $expectedVolumeName))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBeGreaterThanOrEqual(1);

        // Verify the second empty-target guard (countTablesCallCount) received count 0
        // It's called twice: once on first attempt (before failure), once on retry (after volume cleanup)
        expect($countTablesCallCount)->toBe(2);
    });

    it('retry of a row that failed at assertNotRunning issues no down command', function (): void {
        // This test simulates a retry where the previous attempt failed at assertNotRunning
        // (i.e., foreign stack was detected running, but our deployment never started containers)
        // The deployment row has started_at set (from the previous attempt's RUNNING update)
        // but the guard failed BEFORE any container was started.

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row with started_at from a previous failed attempt
        // This simulates: first attempt set RUNNING/started_at, then assertNotRunning threw
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,  // Previous attempt failed
            'phase' => DeploymentPhase::VOLUMES,   // Phase when assertNotRunning runs
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),      // Previous attempt set started_at
            'completed_at' => now()->subHour(),
            'error' => 'assertNotRunning: stack already running',
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        // The executor will return container IDs for assertNotRunning (ps -q)
        // This simulates a foreign stack running
        $executor->responses = array_merge($executor->responses ?? [], [
            // assertNotRunning: ps -q returns container IDs (foreign stack)
            new CommandResult(0, 'foreign-container-123\n', ''),
            // docker logs --tail (for error logging)
            new CommandResult(0, '', ''),
        ]);

        // Create a deployer that will fail at assertNotRunning
        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        // Use the main executor for launcher (it will receive the ps-q response)
        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($executor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // Should still be FAILED (assertNotRunning failure)
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        // Phase remains VOLUMES from the previous attempt (assertNotRunning fails before phase update)
        expect($deployment->phase)->toBe(DeploymentPhase::VOLUMES);

        // KEY ASSERTION: No down command should be issued because this deployment
        // never started any containers (the guard failed before any container start)
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();

        // The assertNotRunning (ps -q) should have been called
        $psqCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], 'ps -q'))
            ->values();
        expect($psqCalls)->toHaveCount(1);
    });

    it('retry of a row that actually started the stack issues down and then assertNotRunning', function (): void {
        // This test simulates a retry where the previous attempt successfully started containers
        // (reached DUMPS or START phase), then failed. The deployment has started_at set
        // and on retry, it should run down() BEFORE assertNotRunning.

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row with started_at from a previous attempt that reached DUMPS phase
        // This means containers WERE started (database import started)
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,   // Previous attempt reached DUMPS (containers started)
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // Add database to manifest so DUMPS phase runs
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'postgres',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secret',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $executor = new DeployRecordingExecutor;
        $callOrder = [];

        // Compose file responses (cat)
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'stage';

            return new CommandResult(0, '', '');
        });
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$callOrder) {
            if (str_contains($cmd, 'up -d')) {
                $callOrder[] = 'importer-up';

                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'count(*)')) {
                return new CommandResult(0, '0', '');
            }
            if (str_contains($cmd, 'pg_restore')) {
                throw new RuntimeException('import failed: connection refused');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        // Use DeployRecordingExecutor for launcher to capture down and assertNotRunning order
        // NOTE: down runs BEFORE assertNotRunning on retry, so responses must be in that order
        $executor->responses = array_merge($executor->responses ?? [], [
            // down command (runs first on retry)
            new CommandResult(0, '', ''),
            // assertNotRunning ps -q (runs after down)
            new CommandResult(0, '', ''),
            // docker logs --tail
            new CommandResult(0, '', ''),
        ]);

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($executor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // Should be FAILED again (importer still fails)
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);

        // KEY ASSERTION: down should run BEFORE assertNotRunning (ps -q)
        // Find the indices of down and assertNotRunning in call order
        // We need to track this differently - let's check the executor executed array
        $downIndex = null;
        $assertIndex = null;

        foreach ($executor->executed as $index => $call) {
            if (str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q')) {
                // Use the FIRST down command (retry cleanup), not the last (failure cleanup)
                if ($downIndex === null) {
                    $downIndex = $index;
                }
            }
            if (str_contains($call['command'], $slug) && str_contains($call['command'], 'ps -q')) {
                $assertIndex = $index;
            }
        }

        expect($downIndex)->not->toBeNull();
        expect($assertIndex)->not->toBeNull();
        expect($downIndex)->toBeLessThan($assertIndex); // down runs before assertNotRunning
    });

    it('foreign stack commands are untouched when retry fails at assertNotRunning', function (): void {
        // This test ensures that when a retry fails at assertNotRunning (foreign stack detected),
        // the foreign stack is not touched (no down command issued against it)
        // The down command would use OUR slug/project name, not the foreign stack's name

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row with started_at from a previous failed attempt at assertNotRunning
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'assertNotRunning: stack already running',
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        // Return container IDs that DON'T match our slug (foreign stack)
        $executor->responses = array_merge($executor->responses ?? [], [
            // assertNotRunning: ps -q returns container IDs from a DIFFERENT project
            new CommandResult(0, 'other-project-container-123\n', ''),
            // docker logs --tail
            new CommandResult(0, '', ''),
        ]);

        $planner = new DeploymentPlanner;

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($executor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $planner,
            $bundle,
            $importer,
            $launcher
        );

        $deployer->deploy($restore);

        // Verify NO down command was issued at all
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();

        // Verify NO volume rm commands were issued (cleanupDatabaseVolumes shouldn't run either)
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values();
        expect($volumeRmCalls)->toBeEmpty();

        // The assertNotRunning was called (ps -q)
        $psqCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'ps -q'))
            ->values();
        expect($psqCalls)->toHaveCount(1);
    });
});
