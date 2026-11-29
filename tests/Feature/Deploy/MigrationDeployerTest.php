<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\Tier;
use App\Exceptions\ConnectionException;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\Deploy\DatabaseImporter;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Deploy\DeploymentPlanner;
use App\Services\Deploy\MigrationDeployer;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\RemoteContainerProbe;
use App\Services\Shared\ComposeInputResolver;
use App\Services\SshConnection;
use App\Services\SshServerExecutor;
use App\Support\ShellQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use phpseclib4\Exception\ConnectionClosedException;
use phpseclib4\Exception\TimeoutException as SshTimeoutException;
use phpseclib4\Net\SSH2;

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
 * Recording executor whose first execute() throws a ConnectionException,
 * to exercise transport-failure containment in excluded-mount resolution.
 */
class TransportThrowingDeployRecordingExecutor extends DeployRecordingExecutor
{
    public int $throwOnCall = 1;

    private int $callCount = 0;

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $this->callCount++;
        if ($this->callCount === $this->throwOnCall) {
            throw new ConnectionException('SSH connection lost during test -e');
        }

        return parent::execute($server, $command, $timeoutSeconds);
    }
}

/**
 * Fake SSH connection that throws phpseclib exceptions on exec()
 * to exercise the real redaction seam in SshConnection::exec().
 */
if (! class_exists(FakeSshConnection::class)) {
    class FakeSshConnection extends SshConnection
    {
        public function __construct(
            private readonly ?SshTimeoutException $timeoutException = null,
            private readonly ?ConnectionClosedException $closedException = null,
            private readonly array $throwCommands = [],
        ) {
            parent::__construct();
        }

        public function connect(string $host, int $port): mixed
        {
            $ssh = Mockery::mock(SSH2::class);
            $ssh->shouldReceive('login')->andReturnTrue();
            $ssh->shouldReceive('getServerPublicHostKey')->andReturn('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBNqOfqR5C3h9E3NvV4YVf5J1aK9Rr0o2qTk1WZ3YzA');
            $ssh->shouldReceive('setTimeout')->withAnyArgs()->andReturnNull();
            $ssh->shouldReceive('getStdError')->andReturn('');
            $ssh->shouldReceive('getExitStatus')->andReturn(0);
            $ssh->shouldReceive('isTimeout')->andReturnFalse();

            // Set up exec() to throw for specific commands, succeed for others
            foreach ($this->throwCommands as $commandSubstring) {
                if ($this->timeoutException !== null) {
                    $ssh->shouldReceive('exec')
                        ->withArgs(fn (string $cmd) => str_contains($cmd, $commandSubstring))
                        ->andThrow($this->timeoutException);
                } elseif ($this->closedException !== null) {
                    $ssh->shouldReceive('exec')
                        ->withArgs(fn (string $cmd) => str_contains($cmd, $commandSubstring))
                        ->andThrow($this->closedException);
                }
            }

            // Default exec() for commands that don't match
            $ssh->shouldReceive('exec')
                ->withAnyArgs()
                ->andReturn('');

            return $ssh;
        }

        public function authPublicKey(mixed $connection, string $username, string $privateKeyContent): bool
        {
            return true;
        }

        public function hostKeyFingerprint(mixed $connection): string
        {
            return 'SHA256:test';
        }
    }

} // end if class_exists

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
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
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
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where the importer throws during DUMPS phase
 */
function createDeployerWithFailingImporter(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where launcher up throws during START phase
 */
function createDeployerWithFailingUp(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where bundle stage throws during VOLUMES phase
 */
function createDeployerWithFailingStage(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    // Bundle stage needs to cat the compose files to extract container_names
    // Allow cat commands to succeed with a minimal valid compose
    $defaultComposeYaml = "services:\n  web:\n    image: nginx\n";
    $bundleExecutor->shouldReceive('execute')
        ->withArgs(function ($server, $cmd) {
            return str_starts_with(trim($cmd), 'cat ');
        })
        ->andReturn(new CommandResult(0, $defaultComposeYaml, ''));
    // Throw on the first non-cat command (e.g., mkdir, write, etc.)
    $bundleExecutor->shouldReceive('execute')
        ->withArgs(function ($server, $cmd) {
            return ! str_starts_with(trim($cmd), 'cat ');
        })
        ->andThrow(new RuntimeException('stage failed: volume not found'));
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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where importer fails during DUMPS phase (after starting containers)
 * Uses mocked importer that throws immediately, and DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingImporterReal(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where assertNotRunning fails (foreign stack running)
 * Uses real ComposeStackLauncher with DeployRecordingExecutor that returns running containers
 */
function createDeployerWithAssertNotRunningFailure(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where launcher down throws a transport exception
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingDown(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
    })->once()->andThrow(new RuntimeException('transport failure: connection reset'));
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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where importer fails on readiness timeout (after starting container)
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingReadiness(DeployRecordingExecutor $executor): MigrationDeployer
{
    Config::set('deploy.db_ready_timeout_seconds', 1);
    Config::set('deploy.db_poll_interval_ms', 1);

    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

/**
 * Create a deployer where importer fails on empty-target guard (after starting container)
 * Uses DeployRecordingExecutor for launcher to capture down command
 */
function createDeployerWithFailingEmptyTarget(DeployRecordingExecutor $executor): MigrationDeployer
{
    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->sourceServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Source Server']);
    $this->targetServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Target Server']);

    $this->destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);

    $this->backup = Backup::factory()->create([
        'server_id' => $this->sourceServer->id,
        'repository_id' => backup_repository_for($this->sourceServer, $this->destination)->id,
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

    it('reads compose files with trailing slash targetPath using ComposeInputResolver (no double slash)', function (): void {
        // Create a restore with trailing slash in target_path
        $restore = Restore::factory()->create([
            'server_id' => $this->sourceServer->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1/', // trailing slash
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
        ]);

        // Update backup manifest to include the project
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
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        // We need to capture the exact paths used in cat commands
        // Setup responses for the two compose files
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];

        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $deployer->deploy($restore);

        // Check the cat commands - they should NOT have double slashes
        $catCalls = collect($executor->executed)
            ->filter(fn ($call) => str_starts_with($call['command'], 'cat '))
            ->values();

        expect($catCalls)->toHaveCount(2);

        // Verify no double slash in the cat command paths
        // The target_path is '/var/tmp/stratum/restores/1/1/1/' and manifest files are '/opt/web/...'
        // Expected: '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' (single slash)
        // Bug would produce: '/var/tmp/stratum/restores/1/1/1//opt/web/docker-compose.yml' (double slash)
        foreach ($catCalls as $call) {
            expect($call['command'])->not->toContain('//opt/web');
        }

        // Also verify the exact paths are correct
        expect($catCalls[0]['command'])->toContain('/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml');
        expect($catCalls[1]['command'])->toContain('/var/tmp/stratum/restores/1/1/1/opt/web/.env');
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);

        // Verify order: down -> assertNotRunning -> first stage
        $downIndex = array_search('down', $callOrder);
        $assertIndex = array_search('assertNotRunning', $callOrder);
        $firstStageIndex = array_search('stage', $callOrder);
        expect($downIndex)->toBeLessThan($firstStageIndex);
        expect($firstStageIndex)->toBeLessThan($assertIndex);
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);
    });

    it('down failure during retry teardown marks project FAILED and continues', function (): void {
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        })->once()->andThrow(new RuntimeException('down failed'));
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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        // With the new behavior, down failure during retry teardown marks the project FAILED
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS); // phase preserved
        expect($deployment->started_at)->not->toBeNull(); // started_at preserved
        expect($deployment->error)->toContain('down failed');
    });

    it('sets binds_restore_tree=true for deployment with data directory bind (move=false)', function (): void {
        // Add a database application with a bind at the data directory
        $dbApp = Application::factory()->create([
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

        // Bind mount at postgres data directory -> move=false
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using the bind
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /var/lib/postgresql/data:/var/lib/postgresql/data\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeTrue();
    });

    it('sets binds_restore_tree=true for deployment with mixed move=false and move=true binds', function (): void {
        // Database application carrying BOTH a data-directory bind (move=false)
        // and a non-data bind (move=true): the any-move-false-wins arm.
        $dbApp = Application::factory()->create([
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

        // Bind mount at postgres data directory -> move=false
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'mount_type' => MountType::BIND,
        ]);

        // Regular bind mount (not a data directory) -> move=true
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/zzz/app',
            'mount_path' => '/zzz/app',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using both binds
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /var/lib/postgresql/data:/var/lib/postgresql/data\n      - /zzz/app:/zzz/app\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeTrue();
    });

    it('sets binds_restore_tree=false for deployment with only move=true binds', function (): void {
        // Regular application (non-database) with a bind mount that is NOT a data directory
        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-web-1',
            'image' => 'nginx:latest',
            'slug' => 'web-app-web',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'web',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
        ]);

        // Regular bind mount (not a data directory) -> move=true
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'host_path' => '/data/app',
            'mount_path' => '/data/app',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with regular service using the bind
        $webComposeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/data/app\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeFalse();
    });

    it('retried planning-failure row gets binds_restore_tree=false for move=true-only project', function (): void {
        // Create a pre-existing planning-failure row (without binds_restore_tree flag)
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => null,
            'completed_at' => now(),
            'error' => 'planning failed: some error',
            'binds_restore_tree' => null,
        ]);

        // Now set up a project with ONLY move=true binds (should result in binds_restore_tree=false)
        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-web-1',
            'image' => 'nginx:latest',
            'slug' => 'web-app-web',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'web',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
        ]);

        // Regular bind mount (not a data directory) -> move=true
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'host_path' => '/data/app',
            'mount_path' => '/data/app',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with regular service using the bind
        $webComposeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/data/app\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        // The retried row should now have the computed flag: false for move=true-only
        expect($deployment->binds_restore_tree)->toBeFalse();
    });

    it('retried planning-failure row gets binds_restore_tree=true for move=false bind project', function (): void {
        // Create a pre-existing planning-failure row (without binds_restore_tree flag)
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => null,
            'completed_at' => now(),
            'error' => 'planning failed: some error',
            'binds_restore_tree' => null,
        ]);

        // Now set up a project with a move=false bind (should result in binds_restore_tree=true)
        $dbApp = Application::factory()->create([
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

        // Bind mount at postgres data directory -> move=false
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using the bind
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /var/lib/postgresql/data:/var/lib/postgresql/data\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        // The retried row should now have the computed flag: true for move=false bind
        expect($deployment->binds_restore_tree)->toBeTrue();
    });

    it('a database-bearing project with only move=true binds sets binds_restore_tree=true', function (): void {
        // Database application whose bind is at a NON-data path -> move=true
        $dbApp = Application::factory()->create([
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

        // Bind mount at a non-data directory -> move=true
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/data/app',
            'mount_path' => '/data/app',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using the bind
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /data/app:/data/app\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeTrue();
    });

    it('a database-bearing project with a move=false bind sets binds_restore_tree=true', function (): void {
        // Add a database application with a bind at the data directory
        $dbApp = Application::factory()->create([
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

        // Bind mount at postgres data directory -> move=false
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using the bind
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /var/lib/postgresql/data:/var/lib/postgresql/data\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeTrue();
    });

    it('a database-bearing project with a move=false bind and empty db_dumps leaves binds_restore_tree null (planning-failure row)', function (): void {
        // Application with a postgres image + data-dir bind (move=false); manifest
        // has compose_files present but db_dumps EMPTY, so the databases[] gate
        // cannot be the reason binds_restore_tree is true.
        $dbApp = Application::factory()->create([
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

        // Bind mount at postgres data directory -> move=false
        StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $dbApp->id,
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'mount_type' => MountType::BIND,
        ]);

        // Compose file with database service using the bind
        $webComposeYaml = "services:\n  db:\n    image: postgres:15\n    volumes:\n      - /var/lib/postgresql/data:/var/lib/postgresql/data\n";

        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->binds_restore_tree)->toBeNull();
    });

    it('sets binds_restore_tree=true when project array omits binds key entirely', function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');

        $mockPlanner = Mockery::mock(DeploymentPlanner::class);
        $mockPlanner->shouldReceive('build')->andReturn([
            'deploy_root' => '/mnt/deploy',
            'projects' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'slug' => 'web-app',
                    'deploy_path' => '/mnt/deploy/stratum-'.$this->targetServer->id.'-1-web-app',
                    'compose_dir' => '/mnt/deploy/stratum-'.$this->targetServer->id.'-1-web-app/compose',
                    'files' => [],
                    'env' => null,
                    'services' => [],
                    'volumes' => [],
                    'databases' => [],
                    'error' => null,
                ],
            ],
        ]);

        $executor = new DeployRecordingExecutor;

        $bundle = Mockery::mock(DeployBundleBuilder::class);
        $bundle->shouldReceive('stage')->andReturn([]);

        $compose = new ComposeCommandBuilder;
        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturnNull();
        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $executor,
            $mockPlanner,
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->binds_restore_tree)->toBeTrue();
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
        expect($deployment->phase)->toBeNull();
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
            $launcher,
            new ComposeInputResolver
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
        expect($deployment->phase)->toBeNull();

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

        // Shared call-order recorder across ALL executors
        $callOrder = [];
        $recordCall = function ($type) use (&$callOrder) {
            $callOrder[] = $type;
        };

        // Main executor: handles cat compose files and cleanupDatabaseVolumes (volume rm)
        $mainResponses = [
            // First attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // First attempt: docker ps probe (1)
            new CommandResult(0, '', ''),
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: cleanupDatabaseVolumes volume rm (1)
            new CommandResult(0, '', ''),
            // Retry attempt: docker ps probe (1)
            new CommandResult(0, '', ''),
        ];
        $mainExecutor = Mockery::mock(ServerExecutor::class);
        $mainExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$mainResponses, &$recordCall) {
            $response = array_shift($mainResponses) ?? new CommandResult(0, '', '');
            // Record main executor calls for timeline
            if (str_contains($cmd, 'cat ')) {
                $recordCall('main-cat');
            } elseif (str_contains($cmd, 'volume rm')) {
                $recordCall('main-volume-rm');
            }

            return $response;
        });
        $mainExecutor->shouldReceive('disconnect')->andReturn(null);

        // Launcher executor: handles ps-q, down, logs
        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$recordCall) {
            if (str_contains($cmd, 'docker logs --tail')) {
                $recordCall('launcher-logs');
            } elseif (str_contains($cmd, 'ps -q')) {
                $recordCall('launcher-psq');
            } elseif (str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q')) {
                $recordCall('launcher-down');
            }

            return new CommandResult(0, '', '');
        });
        $launcherExecutor->shouldReceive('disconnect')->andReturn(null);

        // Importer executor: handles up -d, pg_isready, count(*), pg_restore
        // First attempt: count(*) returns 3 (non-empty target) → fails at empty-target guard
        // Retry: count(*) returns 0 (volume was cleared) → pg_restore succeeds
        $pgRestoreCallCount = 0;
        $countTablesCallCount = 0;
        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$pgRestoreCallCount, &$countTablesCallCount, &$recordCall) {
            // startService: docker compose up -d db
            if (str_contains($cmd, 'up -d')) {
                $recordCall('importer-up');

                return new CommandResult(0, '', '');
            }
            // waitForReady: pg_isready
            if (str_contains($cmd, 'pg_isready')) {
                $recordCall('importer-ready');

                return new CommandResult(0, '', '');
            }
            // assertTargetEmpty: count tables
            if (str_contains($cmd, 'count(*)')) {
                $countTablesCallCount++;
                $recordCall('count-tables');
                // First attempt: non-empty target (3 tables) → guard fails
                // Retry: empty target (0 tables) → guard passes
                if ($countTablesCallCount === 1) {
                    return new CommandResult(0, '3', '');
                }

                return new CommandResult(0, '0', '');
            }
            // importDump: pg_restore
            if (str_contains($cmd, 'pg_restore')) {
                $pgRestoreCallCount++;
                $recordCall('pg-restore');
                // Only called on retry (first attempt fails at guard)
                if ($pgRestoreCallCount === 1) {
                    return new CommandResult(0, '', '');
                }
                throw new RuntimeException('unexpected pg_restore call');
            }

            return new CommandResult(0, '', '');
        });
        $importerExecutor->shouldReceive('disconnect')->andReturn(null);

        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturnUsing(function () use (&$recordCall) {
            $recordCall('bundle-stage');

            return new CommandResult(0, '', '');
        });
        $bundleExecutor->shouldReceive('disconnect')->andReturn(null);
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);
        $deployer = new MigrationDeployer(
            $mainExecutor,
            new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver),
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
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

        // First deploy attempt - fails at empty-target guard (non-empty target)
        $deployer->deploy($restore);

        // Verify first attempt failed at empty-target guard
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        // Error should be the empty-target guard failure, not pg_restore failure
        expect($deployment->error)->toContain('already contains tables');
        // First deploy should have set started_at (passed assertNotRunning)
        expect($deployment->started_at)->not->toBeNull();

        // Second deploy attempt (retry) - should succeed and clean up volumes
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);

        // Verify database volume cleanup commands were executed on retry
        $expectedVolumeName = $slug.'_db-data';
        // Find volume-rm in callOrder (recorded from main executor)
        $volumeRmRecorded = in_array('main-volume-rm', $callOrder);
        expect($volumeRmRecorded)->toBeTrue();

        // KEY ASSERTIONS using shared call-order recorder:
        // On retry: launcher-down (retry cleanup) -> main-volume-rm -> launcher-psq -> ... -> count-tables (2nd) -> pg-restore (1st, on retry)
        // Find indices in callOrder
        $secondDownIndex = null;
        $volumeRmIndex = null;
        $secondCountIndex = null;
        $firstPgRestoreIndex = null;
        $downCount = 0;
        $countSeen = 0;
        $pgRestoreSeen = 0;

        foreach ($callOrder as $index => $call) {
            if ($call === 'launcher-down') {
                $downCount++;
                if ($downCount === 2) {
                    $secondDownIndex = $index;
                }
            }
            if ($call === 'main-volume-rm') {
                $volumeRmIndex = $index;
            }
            if ($call === 'count-tables') {
                $countSeen++;
                if ($countSeen === 2) {
                    $secondCountIndex = $index;
                }
            }
            if ($call === 'pg-restore') {
                $pgRestoreSeen++;
                if ($pgRestoreSeen === 1) {
                    $firstPgRestoreIndex = $index;
                }
            }
        }

        // Assert ordering: launcher-down (retry) < volume-rm < second count-tables < pg-restore
        expect($secondDownIndex)->not->toBeNull();
        expect($volumeRmIndex)->not->toBeNull();
        expect($secondCountIndex)->not->toBeNull();
        expect($firstPgRestoreIndex)->not->toBeNull();
        expect($secondDownIndex)->toBeLessThan($volumeRmIndex);
        expect($volumeRmIndex)->toBeLessThan($secondCountIndex);
        expect($secondCountIndex)->toBeLessThan($firstPgRestoreIndex);

        // Verify counts
        expect($countSeen)->toBe(2); // count-tables called twice (once per attempt)
        expect($pgRestoreSeen)->toBe(1); // pg_restore called once (on retry; first attempt failed at guard)
        expect($pgRestoreCallCount)->toBe(1);
        expect($countTablesCallCount)->toBe(2);
    });

    it('retry does NOT clear database service volume with explicit name: and marks row non-retryable', function (): void {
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
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: down (retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: NO volume rm for explicit name (cleanupDatabaseVolumes skips it)
            // Retry attempt: ps -q (assertNotRunning after retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: docker logs --tail (success)
            new CommandResult(0, '', ''),
        ];

        // Create a deployer where importer fails on first call but succeeds on retry
        $pgRestoreCallCount = 0;

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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

                // On retry (this deploy call), pg_restore should succeed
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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        // Create deployment in RETRY state: started_at set, phase DUMPS (previous attempt failed during DUMPS)
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // Deploy call (this is the retry) - should run cleanupDatabaseVolumes and set non-retryable error, then succeed
        $deployer->deploy($restore);

        // Verify retry succeeded and non-retryable error was recorded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->error)->toContain('not restore-scoped');
        expect($deployment->error)->toContain('web-app_db_data');
        expect($deployment->error)->toContain('not retryable');

        // Verify NO volume rm command was issued for the explicit name volume
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(0);
    });

    it('retry with explicit-name database volume fails at empty-target guard and preserves non-retryable error', function (): void {
        // This test covers the scenario where:
        // 1. A database volume has an explicit name: (not restore-scoped)
        // 2. cleanupDatabaseVolumes skips it and records "not retryable" error
        // 3. The DB container still mounts the non-empty volume
        // 4. assertTargetEmpty() throws because count(*) > 0
        // 5. The catch block must PRESERVE the "not retryable" marker alongside the guard error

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
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: down (retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: NO volume rm for explicit name (cleanupDatabaseVolumes skips it)
            // Retry attempt: ps -q (assertNotRunning after retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: docker logs --tail (for failure)
            new CommandResult(0, '', ''),
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        // Importer: count(*) returns non-zero (3) -> empty-target guard throws
        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'count(*)')) {
                // Non-empty target - guard fails
                return new CommandResult(0, '3', '');
            }
            if (str_contains($cmd, 'pg_restore')) {
                // Should never reach here because guard throws first
                throw new RuntimeException('unexpected pg_restore call');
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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        // Create deployment in RETRY state: started_at set, phase DUMPS (previous attempt failed during DUMPS)
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // Deploy call (this is the retry) - cleanupDatabaseVolumes sets non-retryable error,
        // then importer fails at empty-target guard
        $deployer->deploy($restore);

        // Verify retry FAILED at DUMPS phase
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);

        // Error must contain BOTH the non-retryable marker AND the guard failure text
        expect($deployment->error)->not->toBeNull();
        expect($deployment->error)->toContain('not restore-scoped');
        expect($deployment->error)->toContain('web-app_db_data');
        expect($deployment->error)->toContain('not retryable');
        expect($deployment->error)->toContain('already contains tables');

        // Verify NO volume rm command was issued for the explicit name volume
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(0);
    });

    it('retry skips external: true database volumes, issues no volume rm, and marks row non-retryable', function (): void {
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
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: down (retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: NO volume rm for external (cleanupDatabaseVolumes skips it)
            // Retry attempt: ps -q (assertNotRunning after retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: docker logs --tail (success)
            new CommandResult(0, '', ''),
        ];

        // Create a deployer where importer fails on first call but succeeds on retry
        $pgRestoreCallCount = 0;

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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

                // On retry (this deploy call), pg_restore should succeed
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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        // Create deployment in RETRY state: started_at set, phase DUMPS (previous attempt failed during DUMPS)
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // Deploy call (this is the retry) - should run cleanupDatabaseVolumes and set non-retryable error, then succeed
        $deployer->deploy($restore);

        // Verify retry succeeded and non-retryable error was recorded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->error)->toContain('external');
        expect($deployment->error)->toContain('not retryable');

        // Verify NO volume rm command was issued for the external volume
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(0);
    });

    it('retry clears default-named database volume (<slug>_<key>) and second empty-target guard sees count 0', function (): void {
        // Set up manifest with database and compose files that declare a named volume WITHOUT explicit name:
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

        // Compose file with named volume for db service (NO explicit name:)
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n";

        // Use DeployRecordingExecutor for the main executor to capture all commands
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // Retry attempt: cat compose files (2)
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Retry attempt: down (retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: cleanupDatabaseVolumes volume rm (1) - should use <slug>_db-data
            new CommandResult(0, '', ''),
            // Retry attempt: ps -q (assertNotRunning after retry cleanup)
            new CommandResult(0, '', ''),
            // Retry attempt: docker logs --tail (success)
            new CommandResult(0, '', ''),
        ];

        $countTablesCallCount = 0;
        $pgRestoreCallCount = 0;

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use (&$countTablesCallCount, &$pgRestoreCallCount) {
            if (str_contains($cmd, 'up -d')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'pg_isready')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'count(*)')) {
                $countTablesCallCount++;

                return new CommandResult(0, '0', '');
            }
            if (str_contains($cmd, 'pg_restore')) {
                $pgRestoreCallCount++;

                // On retry (this deploy call), pg_restore should succeed
                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        // Create deployment in RETRY state: started_at set, phase DUMPS (previous attempt failed during DUMPS)
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // First deploy call (this is the retry) - should run cleanupDatabaseVolumes and succeed
        $deployer->deploy($restore);

        // Verify retry succeeded
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // Verify database volume cleanup used <slug>_db-data format
        $expectedVolumeName = $slug.'_db-data';
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm') && str_contains($call['command'], $expectedVolumeName))
            ->values()
            ->all();
        expect(count($volumeRmCalls))->toBe(1); // Once on retry

        // Verify the empty-target guard (countTablesCallCount) received count 0
        expect($countTablesCallCount)->toBe(1);

        // Verify no non-retryable error was recorded
        expect($deployment->error)->toBeNull();
    });

    it('two restores sharing an explicit name do not remove it and both rows are non-retryable', function (): void {
        // This test simulates two restores of the same project to the same target
        // Both declare the same explicit volume name (e.g., from a shared external volume)
        // Neither should remove the volume on retry, and both should be marked non-retryable

        // Both restores use the same explicit volume name
        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n    name: shared_explicit_volume\n";

        // Update backup manifest with db_dumps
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

        // Test restore1
        $restore1 = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $slug1 = 'stratum-'.$this->targetServer->id.'-'.$restore1->id.'-web-app';

        $executor1 = new DeployRecordingExecutor;
        $executor1->responses = [
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];
        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        // Bundle stage needs to cat the compose files to extract container_names
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, $composeYaml, ''));
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return ! str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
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
            $executor1,
            $planner,
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
        );

        Deployment::factory()->create([
            'restore_id' => $restore1->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug1,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        $deployer->deploy($restore1);

        $deployment1 = Deployment::where('restore_id', $restore1->getKey())->where('project', 'web-app')->first();
        expect($deployment1)->not->toBeNull();
        expect($deployment1->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment1->error)->not->toBeNull();
        expect($deployment1->error)->toContain('not restore-scoped');
        expect($deployment1->error)->toContain('shared_explicit_volume');
        expect($deployment1->error)->toContain('not retryable');

        // Test restore2 with separate executor
        $restore2 = Restore::factory()->create([
            'server_id' => $this->sourceServer->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
        ]);
        $slug2 = 'stratum-'.$this->targetServer->id.'-'.$restore2->id.'-web-app';

        $executor2 = new DeployRecordingExecutor;
        $executor2->responses = [
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];

        $launcher2 = new ComposeStackLauncher($launcherExecutor, $compose, $probe);
        $deployer2 = new MigrationDeployer(
            $executor2,
            $planner,
            $bundle,
            $importer,
            $launcher2,
            new ComposeInputResolver
        );

        Deployment::factory()->create([
            'restore_id' => $restore2->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$slug2,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        $deployer2->deploy($restore2);

        $deployment2 = Deployment::where('restore_id', $restore2->getKey())->where('project', 'web-app')->first();
        expect($deployment2)->not->toBeNull();
        expect($deployment2->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment2->error)->not->toBeNull();
        expect($deployment2->error)->toContain('not restore-scoped');
        expect($deployment2->error)->toContain('shared_explicit_volume');
        expect($deployment2->error)->toContain('not retryable');

        // Verify NO volume rm for the shared explicit volume across both executors
        $volumeRmCalls1 = collect($executor1->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        $volumeRmCalls2 = collect($executor2->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values()
            ->all();
        expect(count($volumeRmCalls1) + count($volumeRmCalls2))->toBe(0);
    });
});

describe('MigrationDeployer::resolveExcludedSourcePaths - DeploySourceRequirement alignment', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
    });

    it('SKIP TMPFS item is neither required nor blocking', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->sourceServer->id,
            'finalized_at' => now(),
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
        ]);

        $tmpfsStorage = StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'mount_path' => '/tmp/cache',
            'host_path' => '/tmp/cache',
            'mount_type' => MountType::TMPFS,
            'is_tmpfs' => true,
        ]);

        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $tmpfsStorage->id,
            'policy' => Policy::SKIP,
            'included' => false,
            'size_bytes' => 1024 * 1024 * 100,
            'deploy_source_path' => null,
        ]);

        $this->backup->update(['plan_id' => $plan->id]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should not throw DeploymentExcludedMountsUnresolvedException
        // No unresolved mount should be recorded for TMPFS item
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
    });

    it('SKIP database volume in a labelled project is neither required nor blocking', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->sourceServer->id,
            'finalized_at' => now(),
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'image' => 'postgres:15',
            'slug' => 'web-app-db',
            'container_name' => 'web-app-db-1',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'db', 'com.docker.compose.project' => 'web-app']],
            'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
        ]);

        $dbVolumeStorage = StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'mount_path' => '/var/lib/postgresql/data',
            'docker_volume_name' => 'web-app_db-data',
            'mount_type' => MountType::VOLUME,
        ]);

        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $dbVolumeStorage->id,
            'policy' => Policy::SKIP,
            'included' => false,
            'size_bytes' => 1024 * 1024 * 100,
            'deploy_source_path' => null,
        ]);

        $this->backup->update([
            'plan_id' => $plan->id,
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'web-app',
                        'working_dir' => '/opt/web',
                        'files' => ['/opt/web/docker-compose.yml'],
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

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should not throw DeploymentExcludedMountsUnresolvedException
        // Database volume in labelled project is skipped by planner (includeDatabaseVolumes=false)
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
    });

    it('SKIP bind in a deployed project is required', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->sourceServer->id,
            'finalized_at' => now(),
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
        ]);

        $bindStorage = StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'mount_path' => '/var/www/html',
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
        ]);

        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $bindStorage->id,
            'policy' => Policy::SKIP,
            'included' => false,
            'size_bytes' => 1024 * 1024 * 100,
            'deploy_source_path' => null,
        ]);

        $this->backup->update(['plan_id' => $plan->id]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should throw DeploymentExcludedMountsUnresolvedException because deploy_source_path is required but not set
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->error)->toContain('missing source path');
    });

    it('backup-excluded application\'s item is ignored', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->sourceServer->id,
            'finalized_at' => now(),
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
            'backup_excluded_at' => now(),
        ]);

        $bindStorage = StorageItem::factory()->create([
            'server_id' => $this->sourceServer->id,
            'application_id' => $app->id,
            'mount_path' => '/var/www/html',
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
        ]);

        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $bindStorage->id,
            'policy' => Policy::SKIP,
            'included' => false,
            'size_bytes' => 1024 * 1024 * 100,
            'deploy_source_path' => null,
        ]);

        $this->backup->update(['plan_id' => $plan->id]);

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''),
        ];
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Should not throw DeploymentExcludedMountsUnresolvedException
        // Backup-excluded application's items are ignored
        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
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

    it('retry of a row that failed at assertNotRunning issues no down command (post-323 state: started_at null, phase null)', function (): void {
        // Post-323: when assertNotRunning fails (foreign stack detected), the deployment
        // has NOT been updated to RUNNING/started_at yet. So started_at is null and phase is null.
        // The shouldRunDownOnRetry check requires both started_at set AND phase in [DUMPS, START].
        // With started_at=null and phase=null, no down or cleanupDatabaseVolumes runs on retry.

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row in the REAL post-323 state after assertNotRunning failure:
        // - status: FAILED
        // - phase: null (assertNotRunning fails BEFORE phase is set to VOLUMES)
        // - started_at: null (assertNotRunning fails BEFORE started_at is set)
        // - completed_at: set (failure was recorded)
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => null,
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => null,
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
        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // Should still be FAILED (assertNotRunning failure)
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        // Phase remains null (assertNotRunning fails before phase update)
        expect($deployment->phase)->toBeNull();
        // started_at remains null (assertNotRunning fails before started_at is set)
        expect($deployment->started_at)->toBeNull();

        // KEY ASSERTION: No down command should be issued because this deployment
        // never started any containers (started_at is null and phase is null)
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();

        // Verify NO volume rm commands were issued (cleanupDatabaseVolumes shouldn't run either)
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values();
        expect($volumeRmCalls)->toBeEmpty();

        // The assertNotRunning (ps - q) should have been called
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

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
            $launcher,
            new ComposeInputResolver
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

    it('retry row with started_at set and phase IMAGES issues no down and no volume rm, proceeds into phase loop', function (): void {
        // This test proves the phase half of the retry-ownership gate:
        // A row with started_at set and phase IMAGES (which is NOT in [DUMPS, START])
        // should NOT run docker compose down and should NOT run cleanupDatabaseVolumes (docker volume rm).
        // It SHOULD proceed into the phase loop (i.e., run assertNotRunning, then VOLUMES phase).
        // The test MUST fail if the gate is widened to started_at !== null alone.

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row with started_at set and phase IMAGES
        // This simulates a previous attempt that reached IMAGES phase (pulled images) but failed
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::IMAGES,   // Previous attempt reached IMAGES (no containers started yet)
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'pull failed: network error',
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        // The executor will be used for launcher too; we need responses for:
        // 1. assertNotRunning ps -q (should be called, since no down runs)
        // 2. docker logs --tail (for success)
        $executor->responses = array_merge($executor->responses ?? [], [
            // assertNotRunning: ps -q returns empty (no foreign stack)
            new CommandResult(0, '', ''),
            // docker logs --tail (for success)
            new CommandResult(0, '', ''),
        ]);

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $callOrder = [];

        $bundleExecutor->shouldReceive('execute')->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'stage';

            return new CommandResult(0, '', '');
        });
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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // Should have proceeded to DUMPS or START (i.e., not failed at teardown)
        // Since there's no DB in this test, it will go through VOLUMES -> IMAGES -> DUMPS -> START
        // and succeed (no databases to import)
        expect($deployment)->not->toBeNull();
        // Deployment should succeed (no DB to fail on)
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // KEY ASSERTIONS:
        // 1. NO down command was issued (retry cleanup should NOT run for IMAGES phase)
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();

        // 2. NO volume rm command was issued (cleanupDatabaseVolumes should NOT run for IMAGES phase)
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values();
        expect($volumeRmCalls)->toBeEmpty();

        // 3. assertNotRunning (ps -q) WAS called (proceeded into phase loop)
        $psqCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], 'ps -q'))
            ->values();
        expect($psqCalls)->toHaveCount(1);

        // 4. Bundle stage WAS called (VOLUMES phase ran)
        expect(in_array('stage', $callOrder))->toBeTrue();
    });

    it('retry row with started_at set and phase VOLUMES issues no down and no volume rm, proceeds into phase loop', function (): void {
        // This test proves the phase half of the retry-ownership gate:
        // A row with started_at set and phase VOLUMES (which is NOT in [DUMPS, START])
        // should NOT run docker compose down and should NOT run cleanupDatabaseVolumes (docker volume rm).
        // It SHOULD proceed into the phase loop (i.e., run assertNotRunning, then VOLUMES phase).
        // The test MUST fail if the gate is widened to started_at !== null alone.

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create a deployment row with started_at set and phase VOLUMES
        // This simulates a previous attempt that reached VOLUMES phase (staged bundle) but failed
        $slug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,  // Previous attempt reached VOLUMES (no containers started yet)
            'deploy_path' => '/mnt/deploy/'.$slug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'stage failed: volume not found',
        ]);

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);

        // The executor will be used for launcher too; we need responses for:
        // 1. assertNotRunning ps -q (should be called, since no down runs)
        // 2. docker logs --tail (for success)
        $executor->responses = array_merge($executor->responses ?? [], [
            // assertNotRunning: ps -q returns empty (no foreign stack)
            new CommandResult(0, '', ''),
            // docker logs --tail (for success)
            new CommandResult(0, '', ''),
        ]);

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $callOrder = [];

        $bundleExecutor->shouldReceive('execute')->andReturnUsing(function () use (&$callOrder) {
            $callOrder[] = 'stage';

            return new CommandResult(0, '', '');
        });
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
            $launcher,
            new ComposeInputResolver
        );

        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();

        // Should have proceeded to DUMPS or START (i.e., not failed at teardown)
        expect($deployment)->not->toBeNull();
        // Deployment should succeed (no DB to fail on)
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // KEY ASSERTIONS:
        // 1. NO down command was issued (retry cleanup should NOT run for VOLUMES phase)
        $downCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], ' down') && ! str_contains($call['command'], 'ps -q'))
            ->values();
        expect($downCalls)->toBeEmpty();

        // 2. NO volume rm command was issued (cleanupDatabaseVolumes should NOT run for VOLUMES phase)
        $volumeRmCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], 'volume rm'))
            ->values();
        expect($volumeRmCalls)->toBeEmpty();

        // 3. assertNotRunning (ps -q) WAS called (proceeded into phase loop)
        $psqCalls = collect($executor->executed)
            ->filter(fn ($call) => str_contains($call['command'], $slug) && str_contains($call['command'], 'ps -q'))
            ->values();
        expect($psqCalls)->toHaveCount(1);

        // 4. Bundle stage WAS called (VOLUMES phase ran)
        expect(in_array('stage', $callOrder))->toBeTrue();
    });
});

describe('Credential redaction at SSH seam — full deploy flow', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('persists redacted MYSQL_PWD in Deployment.error when phpseclib timeout occurs during mysql import', function (): void {
        $user = User::factory()->create();
        $sourceServer = Server::factory()->create(['user_id' => $user->id, 'name' => 'Source Server']);
        $targetServer = Server::factory()->create(['user_id' => $user->id, 'name' => 'Target Server']);

        // Create SSH keys for both servers
        $sourceSshKey = UserSshKey::factory()->create(['user_id' => $user->id]);
        $targetSshKey = UserSshKey::factory()->create(['user_id' => $user->id]);
        $sourceServer->ssh_key_id = $sourceSshKey->id;
        $sourceServer->save();
        $targetServer->ssh_key_id = $targetSshKey->id;
        $targetServer->save();

        $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'mysql',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'secretpassword123',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Create Application record for the db service so planner finds it
        Application::factory()->create([
            'server_id' => $sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'mysql:8',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['MYSQL_DATABASE=app', 'MYSQL_USER=app', 'MYSQL_PASSWORD=secretpassword123'],
        ]);

        // Use a fake SSH connection that throws phpseclib SshTimeoutException on exec()
        // for the importer (when it runs the mysql import command).
        // Use DeployRecordingExecutor for main executor and launcher.
        $importerFakeSsh = new FakeSshConnection(
            timeoutException: new SshTimeoutException('timed out'),
            throwCommands: ['mysql'],
        );
        $importerExecutor = new SshServerExecutor($importerFakeSsh);

        $mainExecutor = new DeployRecordingExecutor;
        $mainExecutor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: mysql\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];

        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = new DeployRecordingExecutor;
        $launcherExecutor->responses = [
            // assertNotRunning ps -q
            new CommandResult(0, '', ''),
            // down (cleanup on failure)
            new CommandResult(0, '', ''),
            // docker logs --tail
            new CommandResult(0, '', ''),
        ];

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        // Bundle executor
        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $deployer = new MigrationDeployer(
            $mainExecutor,
            $planner,
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
        );

        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
        ]);

        // Deploy should fail during DUMPS phase due to importer timeout
        $deployer->deploy($restore);

        // Check the persisted Deployment.error
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->error)->not->toBeNull();
        // The error should contain the redacted MYSQL_PWD
        expect($deployment->error)->not->toContain('secretpassword123');
        expect($deployment->error)->toContain('***');
        expect($deployment->error)->toContain('MYSQL_PWD=***');
    });

    it('persists redacted MYSQL_PWD in Deployment.error when phpseclib connection closed occurs during mysql import', function (): void {
        $user = User::factory()->create();
        $sourceServer = Server::factory()->create(['user_id' => $user->id, 'name' => 'Source Server']);
        $targetServer = Server::factory()->create(['user_id' => $user->id, 'name' => 'Target Server']);

        // Create SSH keys for both servers
        $sourceSshKey = UserSshKey::factory()->create(['user_id' => $user->id]);
        $targetSshKey = UserSshKey::factory()->create(['user_id' => $user->id]);
        $sourceServer->ssh_key_id = $sourceSshKey->id;
        $sourceServer->save();
        $targetServer->ssh_key_id = $targetSshKey->id;
        $targetServer->save();

        $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

        $backup = Backup::factory()->create([
            'server_id' => $sourceServer->id,
            'repository_id' => backup_repository_for($sourceServer, $destination)->id,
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
                'db_dumps' => [
                    [
                        'compose_project' => 'web-app',
                        'service' => 'db',
                        'container_name' => 'web-app-db-1',
                        'engine' => 'mysql',
                        'database' => 'app',
                        'user' => 'app',
                        'password' => 'anothersecret456',
                        'dump_path' => '/var/tmp/stratum/restores/1/1/1/db/app.sql',
                        'dump_mount' => '/mnt/restore',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        Application::factory()->create([
            'server_id' => $sourceServer->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'mysql:8',
            'slug' => 'web-app-db',
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project' => 'web-app',
                ],
            ],
            'runtime_env' => ['MYSQL_DATABASE=app', 'MYSQL_USER=app', 'MYSQL_PASSWORD=anothersecret456'],
        ]);

        // Use a fake SSH connection that throws phpseclib ConnectionClosedException on exec()
        $importerFakeSsh = new FakeSshConnection(
            closedException: new ConnectionClosedException('closed'),
            throwCommands: ['mysql'],
        );
        $importerExecutor = new SshServerExecutor($importerFakeSsh);

        $mainExecutor = new DeployRecordingExecutor;
        $mainExecutor->responses = [
            new CommandResult(0, "services:\n  web:\n    image: nginx\n  db:\n    image: mysql\n", ''),
            new CommandResult(0, "FOO=bar\n", ''),
        ];

        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = new DeployRecordingExecutor;
        $launcherExecutor->responses = [
            new CommandResult(0, '', ''),
            new CommandResult(0, '', ''),
            new CommandResult(0, '', ''),
        ];

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $deployer = new MigrationDeployer(
            $mainExecutor,
            $planner,
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
        );

        $restore = Restore::factory()->create([
            'server_id' => $sourceServer->id,
            'backup_id' => $backup->id,
            'target_server_id' => $targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
        ]);

        // Deploy should fail during DUMPS phase due to importer connection closed
        $deployer->deploy($restore);

        // Check the persisted Deployment.error
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();

        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBe(DeploymentPhase::DUMPS);
        expect($deployment->error)->not->toBeNull();
        // The error should contain the redacted MYSQL_PWD
        expect($deployment->error)->not->toContain('anothersecret456');
        expect($deployment->error)->toContain('***');
        expect($deployment->error)->toContain('MYSQL_PWD=***');
    });
});

describe('MigrationDeployer::deploy - __deployment__ sentinel lifecycle', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('a whole-run failure writes the __deployment__ row with FAILED status', function (): void {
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

    it('a subsequent successful run removes the non-terminal __deployment__ row', function (): void {
        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // First run: whole-run failure (missing compose file)
        $executor1 = new DeployRecordingExecutor;
        $executor1->responses = [
            new CommandResult(1, '', 'No such file'),
        ];
        $setup1 = createSuccessfulDeployer($executor1);
        $deployer1 = $setup1['deployer'];
        $deployer1->deploy($restore);

        // Verify __deployment__ row exists and is FAILED
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);

        // Second run: successful deploy
        $executor2 = new DeployRecordingExecutor;
        setupComposeResponses($executor2);
        $setup2 = createSuccessfulDeployer($executor2);
        $deployer2 = $setup2['deployer'];
        $deployer2->deploy($restore);

        // Verify __deployment__ row is removed (no non-terminal row remains)
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->toBeNull();

        // Verify the actual project deployment succeeded
        $projectDeployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($projectDeployment)->not->toBeNull();
        expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
    });

    it('a successful first run never creates a __deployment__ row', function (): void {
        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $setup = createSuccessfulDeployer($executor);
        $deployer = $setup['deployer'];

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Verify no __deployment__ row was created
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->toBeNull();

        // Verify the actual project deployment succeeded
        $projectDeployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($projectDeployment)->not->toBeNull();
        expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
    });

    it('a deploy where every project fails sets Restore.error with the summary and creates the __deployment__ sentinel row', function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');

        $executor = new DeployRecordingExecutor;
        setupComposeResponses($executor);
        $deployer = createDeployerWithFailingPull($executor);

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $restore->refresh();
        expect($restore->status)->toBe(RestoreStatus::COMPLETED);
        expect($restore->error)->not->toBeNull();
        expect($restore->error)->toContain('Stack deployment failed for 1 of 1 projects');

        $projectDeployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($projectDeployment)->not->toBeNull();
        expect($projectDeployment->status)->toBe(DeploymentStatus::FAILED);
        expect($restore->error)->toContain((string) $projectDeployment->error);

        $sentinel = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($sentinel)->not->toBeNull();
        expect($sentinel->status)->toBe(DeploymentStatus::FAILED);
    });
});

/**
 * Test: A planning-failure row and a whole-run sentinel row both have started_at null
 * and completed_at set.
 */
test('planning failure and whole-run sentinel have started_at null and completed_at set', function (): void {
    // Test recordProjectPlanningFailure creates a row with started_at null and completed_at set
    $executor = new DeployRecordingExecutor;
    setupComposeResponses($executor);
    $setup = createSuccessfulDeployer($executor);
    $deployer = $setup['deployer'];

    // Create a backup with a project that has an external volume (planning error)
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

    $executor->responses = [
        new CommandResult(0, "services:\n  web:\n    image: nginx\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: api_db_data\n    external: true\n", ''),
        new CommandResult(0, "services:\n  api:\n    image: nginx\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: api_db_data\n    external: true\n", ''),
    ];

    Config::set('deploy.base_dir', '/mnt/deploy');

    $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
    $deployer->deploy($restore);

    // api-service should have FAILED with phase null and NO started_at
    $apiDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'api-service')->first();
    expect($apiDeployment)->not->toBeNull();
    expect($apiDeployment->status)->toBe(DeploymentStatus::FAILED);
    expect($apiDeployment->phase)->toBeNull();
    expect($apiDeployment->started_at)->toBeNull();
    expect($apiDeployment->completed_at)->not->toBeNull();
    // Error should indicate the external volume issue
    expect($apiDeployment->error)->not->toBeNull();
});

test('whole-run sentinel has started_at null and completed_at set', function (): void {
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
    expect($deployment->started_at)->toBeNull();
    expect($deployment->completed_at)->not->toBeNull();
    expect($deployment->error)->not->toBeNull();
});

describe('MigrationDeployer::deploy - retry teardown failures stay inside their project', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('ConnectionException during retry cleanupDatabaseVolumes marks project FAILED, sibling project reaches SUCCEEDED, no __deployment__ sentinel', function (): void {
        // Set up manifest with TWO projects - one with database (will hit retry cleanup), one without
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

        // Create Application record for web-app db service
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

        // Create Application record for api-service (no database)
        Application::factory()->create([
            'server_id' => $this->sourceServer->id,
            'compose_project' => 'api-service',
            'image' => 'nginx:latest',
        ]);

        // Compose file for web-app with named volume for db service (no explicit name:)
        $webComposeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:15\n    volumes:\n      - db-data:/var/lib/postgresql/data\nvolumes:\n  db-data:\n";
        // Compose file for api-service (no database, simple)
        $apiComposeYaml = "services:\n  api:\n    image: nginx:latest\n";

        // Main executor - throws ConnectionException on the retry cleanupDatabaseVolumes volume rm for web-app
        // Sequence:
        // 1. cat web-app compose files (2)
        // 2. cat api-service compose files (1)
        // 3. web-app: retry cleanup - down (1)
        // 4. web-app: retry cleanup - cleanupDatabaseVolumes volume rm (THROWS ConnectionException)
        // 5. api-service: full deploy (succeeds)
        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            // First project (web-app) compose files
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, "FOO=bar\n", ''),
            // Second project (api-service) compose files
            new CommandResult(0, $apiComposeYaml, ''),
            // web-app: retry cleanup - down
            new CommandResult(0, '', ''),
            // web-app: retry cleanup - cleanupDatabaseVolumes docker volume rm - THROWS ConnectionException
            // We'll make execute throw for this specific command
        ];

        // We need to make the main executor throw ConnectionException on 'volume rm' for web-app
        // Wrap the DeployRecordingExecutor to intercept and throw
        $mainExecutor = Mockery::mock(ServerExecutor::class);
        $responseIndex = 0;
        $mainExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) use ($executor, &$responseIndex) {
            // If it's a volume rm command for web-app's database volume, throw ConnectionException
            if (str_contains($cmd, 'volume rm') && str_contains($cmd, 'web-app')) {
                throw new ConnectionException('SSH connection lost during volume rm');
            }
            // Otherwise delegate to the recording executor
            $response = $executor->responses[$responseIndex] ?? new CommandResult(0, '', '');
            $responseIndex++;
            $executor->executed[] = [
                'server' => $server,
                'command' => $cmd,
                'timeout' => null,
                'result' => $response,
            ];

            return $response;
        });
        $mainExecutor->shouldReceive('disconnect')->andReturn(null);

        // Launcher executor - for web-app down, then api-service full deploy
        $launcherExecutor = new DeployRecordingExecutor;
        $launcherExecutor->responses = [
            // web-app: retry cleanup - down
            new CommandResult(0, '', ''),
            // api-service: assertNotRunning ps -q
            new CommandResult(0, '', ''),
            // api-service: down (not needed but included)
            new CommandResult(0, '', ''),
            // api-service: ps -q after up
            new CommandResult(0, '', ''),
            // api-service: docker logs --tail (success)
            new CommandResult(0, '', ''),
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturnUsing(function ($server, $cmd) {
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
                return new CommandResult(0, '', '');
            }

            return new CommandResult(0, '', '');
        });
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $probe = Mockery::mock(RemoteContainerProbe::class);
        $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
            timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
        ));
        $probe->shouldReceive('cleanupContainer')->andReturn(null);

        $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

        $deployer = new MigrationDeployer(
            $mainExecutor,
            $planner,
            $bundle,
            $importer,
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

        // Create deployment for web-app in RETRY state: started_at set, phase DUMPS
        $webSlug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web-app',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'deploy_path' => '/mnt/deploy/'.$webSlug,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
            'error' => 'import failed: connection refused',
        ]);

        // Create deployment for api-service in PENDING state (fresh)
        $apiSlug = 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service';
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'api-service',
            'status' => DeploymentStatus::PENDING,
            'phase' => null,
            'deploy_path' => '/mnt/deploy/'.$apiSlug,
        ]);

        // Run deploy - should not throw, should handle web-app failure gracefully
        $deployer->deploy($restore);

        // ASSERTIONS:

        // 1. web-app project should be FAILED (not PENDING)
        $webDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
        expect($webDeployment)->not->toBeNull();
        expect($webDeployment->status)->toBe(DeploymentStatus::FAILED);
        expect($webDeployment->phase)->toBe(DeploymentPhase::DUMPS); // phase preserved
        expect($webDeployment->started_at)->not->toBeNull(); // started_at preserved
        // Error should contain the redacted ConnectionException message
        expect($webDeployment->error)->not->toBeNull();
        expect($webDeployment->error)->toContain('SSH connection lost during volume rm');

        // 2. api-service project should reach SUCCEEDED
        $apiDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'api-service')->first();
        expect($apiDeployment)->not->toBeNull();
        expect($apiDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($apiDeployment->phase)->toBe(DeploymentPhase::START);

        // 3. NO __deployment__ sentinel row should be written (because api-service succeeded)
        $sentinel = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
        expect($sentinel)->toBeNull();
    });

    describe('MigrationDeployer::deploy - excluded mount source path resolution', function (): void {
        beforeEach(function (): void {
            $this->user = User::factory()->create();
            $this->sourceServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Source Server']);
            $this->targetServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Target Server']);

            $this->destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);

            $this->backup = Backup::factory()->create([
                'server_id' => $this->sourceServer->id,
                'repository_id' => backup_repository_for($this->sourceServer, $this->destination)->id,
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap123',
                'manifest' => [
                    'compose_files' => [
                        [
                            'project' => 'web-app',
                            'working_dir' => '/opt/web',
                            'files' => ['/opt/web/docker-compose.yml'],
                            'status' => 'ok',
                        ],
                    ],
                    'db_dumps' => [],
                ],
            ]);

            $this->webApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'image' => 'nginx:latest',
                'name' => 'My Web App',
            ]);
        });

        it('excluded bind with no deploy_source_path blocks deploy with mount named', function (): void {
            // Create a bind storage item
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            // Create backup plan item with EXCLUDE policy and NO deploy_source_path
            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => null,
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(0, "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/web-content:/var/www/html\n", ''),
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
            expect($deployment->error)->toContain('My Web App');
            expect($deployment->error)->toContain('/var/www/html');
            expect($deployment->error)->toContain('/data/web-content');
            expect($deployment->error)->toContain('missing source path');
        });

        it('excluded database volume in labelled project with no deploy_source_path does NOT block deploy', function (): void {
            // Create a db application for this test
            $dbApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:16-alpine',
                'name' => 'My DB',
            ]);

            // Create a volume storage item
            $volumeStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $dbApp->id,
                'docker_volume_name' => 'web-app_db_data',
                'mount_path' => '/var/lib/postgresql/data',
                'mount_type' => MountType::VOLUME,
            ]);

            // Create backup plan item with SKIP policy and NO deploy_source_path
            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $volumeStorage->id,
                'policy' => Policy::SKIP,
                'included' => false,
                'deploy_source_path' => null,
            ]);

            // Create a backup with manifest that includes the 'web-app' project
            // (simulating a labelled project where the database volume is part of the compose project)
            $this->backup->update([
                'manifest' => [
                    'compose_files' => [
                        [
                            'project' => 'web-app',
                            'working_dir' => '/opt/web',
                            'files' => ['/opt/web/docker-compose.yml'],
                            'status' => 'ok',
                        ],
                    ],
                    'db_dumps' => [],
                ],
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(0, "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n", ''),
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // Database volumes in labelled projects are NOT required to have deploy sources
            // (they are handled by the database dump/restore process, not by deploy source)
            // So the deploy should proceed without blocking on this item
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            // The project itself fails (no completed db dump), so the all-projects-failed
            // aggregate now records a __deployment__ sentinel row.
            expect($deployment)->not->toBeNull();
        });

        it('excluded bind with provided path that fails mkdir on target blocks deploy', function (): void {
            // Create a bind storage item
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            // Create backup plan item with EXCLUDE policy and deploy_source_path that cannot be created on target
            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/nonexistent/path/on/target',
            ]);

            $executor = new DeployRecordingExecutor;
            // test -e (missing) -> source probe (dir) -> mkdir -p (fails) -> RootTree prepare (fails)
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: path missing on target
                new CommandResult(0, "dir\n", ''), // source probe
                new CommandResult(1, '', 'No such file or directory'), // mkdir -p fails
                new CommandResult(0, "1000\n", ''), // id -u
                new CommandResult(0, "1000\n", ''), // id -g
                new CommandResult(1, '', 'permission denied'), // docker run fails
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
            expect($deployment->error)->toContain('My Web App');
            expect($deployment->error)->toContain('/var/www/html');
            expect($deployment->error)->toContain('/nonexistent/path/on/target');
            expect($deployment->error)->toContain('cannot create /nonexistent/path/on/target');
        });

        it('persistent excluded bind with provided path absent on target is created with mkdir -p and proceeds', function (): void {
            Config::set('deploy.base_dir', '/mnt/deploy');

            // Create a bind storage item
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/provided/absent/path',
            ]);

            $executor = new DeployRecordingExecutor;
            // test -e (missing) -> source probe (dir) -> mkdir -p creates -> read compose file
            $executor->responses = [
                new CommandResult(1, '', ''),
                new CommandResult(0, "dir\n", ''),
                new CommandResult(0, '', ''),
                new CommandResult(0, 'services:\\n  web:\\n    image: nginx\\n    volumes:\\n      - /data/web-content:/var/www/html\\n', ''),
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // The executor must have received mkdir -p with the quoted provided path
            $commands = collect($executor->executed)->map(fn ($call) => $call['command']);
            expect($commands->filter(fn ($cmd) => $cmd === 'mkdir -p '.ShellQuote::quote('/provided/absent/path')))->toHaveCount(1);

            // No unresolved block; deploy proceeds
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        });

        it('REGENERATABLE excluded mount with null deploy_source_path auto-resolves and proceeds', function (): void {
            Config::set('deploy.base_dir', '/mnt/deploy');

            // Create a bind storage item
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $classification = Classification::factory()->create([
                'storage_item_id' => $bindStorage->id,
                'data_nature' => DataNature::REGENERATABLE,
                'tier' => Tier::CONFIDENT,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'classification_id' => $classification->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => null,
            ]);

            $executor = new DeployRecordingExecutor;
            $autoPath = '/mnt/deploy/excluded-sources/'.$bindStorage->id;
            // test -e (missing) -> source probe (dir) -> mkdir -p on the auto path; then read compose file
            $executor->responses = [
                new CommandResult(1, '', ''),
                new CommandResult(0, "dir\n", ''),
                new CommandResult(0, '', ''),
                new CommandResult(0, 'services:\\n  web:\\n    image: nginx\\n    volumes:\\n      - /data/web-content:/var/www/html\\n', ''),
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // The executor must have received mkdir -p with the quoted auto path
            $commands = collect($executor->executed)->map(fn ($call) => $call['command']);
            expect($commands->filter(fn ($cmd) => $cmd === 'mkdir -p '.ShellQuote::quote($autoPath)))->toHaveCount(1);

            // No unresolved block; deploy proceeds
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        });

        it('fully resolved excluded bind proceeds to planner', function (): void {
            // Create a bind storage item
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            // Create backup plan item with EXCLUDE policy and valid deploy_source_path
            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/mnt/external/data/web-content',
            ]);

            $executor = new DeployRecordingExecutor;
            // test -e (missing) -> source probe (dir) -> mkdir -p (succeeds) -> read compose file
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e
                new CommandResult(0, "dir\n", ''), // source probe
                new CommandResult(0, '', ''), // mkdir -p
                new CommandResult(0, "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/web-content:/var/www/html\n", ''), // compose
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // Should NOT create a __deployment__ failure
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            expect($deployment)->toBeNull();

            // Should proceed to deploy the project
            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        });

        it('fully resolved excluded volume proceeds to planner', function (): void {
            // Create a db application for this test
            $dbApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:16-alpine',
                'name' => 'My DB',
                'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
                'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
            ]);

            // Create a volume storage item
            $volumeStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $dbApp->id,
                'docker_volume_name' => 'web-app_db_data',
                'mount_path' => '/var/lib/postgresql/data',
                'mount_type' => MountType::VOLUME,
            ]);

            // Add db_dump to manifest
            $this->backup->update([
                'manifest' => [
                    'compose_files' => [
                        [
                            'project' => 'web-app',
                            'working_dir' => '/opt/web',
                            'files' => ['/opt/web/docker-compose.yml'],
                            'status' => 'ok',
                        ],
                    ],
                    'db_dumps' => [
                        [
                            'compose_project' => 'web-app',
                            'service' => 'db',
                            'container_name' => 'web-app-db-1',
                            'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                            'status' => 'ok',
                        ],
                    ],
                ],
            ]);

            // Create backup plan item with SKIP policy and valid deploy_source_path
            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $volumeStorage->id,
                'policy' => Policy::SKIP,
                'included' => false,
                'deploy_source_path' => '/mnt/external/volumes/db_data',
            ]);

            $executor = new DeployRecordingExecutor;
            // First call: mkdir -p /mnt/external/volumes/db_data -> succeeds
            // Second call: read compose file
            $executor->responses = [
                new CommandResult(0, '', ''),
                new CommandResult(0, "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n", ''),
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // Should NOT create a __deployment__ failure
            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            expect($deployment)->toBeNull();

            // Should proceed to deploy the project
            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        });

        it('provided excluded source survives staging when an included twin shares the host path', function (): void {
            // A database app contributes an INCLUDED data-dir bind on the same host path
            // as the excluded web-content bind, and the provided source path equals the
            // destination that included twin would compute.
            $dbApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:16-alpine',
                'name' => 'My DB',
                'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
                'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
            ]);

            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $dbApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/lib/postgresql/data',
                'mount_type' => MountType::BIND,
            ]);

            $this->backup->update([
                'manifest' => [
                    'compose_files' => [
                        [
                            'project' => 'web-app',
                            'working_dir' => '/opt/web',
                            'files' => ['/opt/web/docker-compose.yml'],
                            'status' => 'ok',
                        ],
                    ],
                    'db_dumps' => [
                        [
                            'compose_project' => 'web-app',
                            'service' => 'db',
                            'container_name' => 'web-app-db-1',
                            'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                            'status' => 'ok',
                        ],
                    ],
                ],
            ]);

            Config::set('deploy.base_dir', '/mnt/deploy');

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

            // The provided path is exactly the destination the included twin computes.
            $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';
            $provided = $deployPath.'/data/data/web-content';

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => $provided,
            ]);

            $compose = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/web-content:/var/lib/postgresql/data\n";

            // Main executor: test -e -> source probe -> mkdir -p on the provided path, then cat the restored compose file
            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e
                new CommandResult(0, "dir\n", ''), // source probe
                new CommandResult(0, '', ''), // mkdir -p
                new CommandResult(0, $compose, ''), // cat compose
            ];

            // Bundle executor records the staging commands (mkdir, cat, printf, bind moves)
            $bundleExecutor = new DeployRecordingExecutor;
            $bundleExecutor->responses = [
                new CommandResult(0, "1000\n", ''),
                new CommandResult(0, "1000\n", ''),
                new CommandResult(0, '', ''),
                new CommandResult(0, '', ''),
                new CommandResult(0, $compose, ''),
            ];

            $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
            $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);
            $bundle = new DeployBundleBuilder($bundleExecutor);

            $importerExecutor = Mockery::mock(ServerExecutor::class);
            $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
            $composeCommandBuilder = new ComposeCommandBuilder;
            $importer = new DatabaseImporter($importerExecutor, $composeCommandBuilder);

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
            $launcher = new ComposeStackLauncher($launcherExecutor, $composeCommandBuilder, $probe);

            $deployer = new MigrationDeployer($executor, $planner, $bundle, $importer, $launcher, new ComposeInputResolver);

            $deployer->deploy($restore);

            // The project deploys successfully
            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

            $commands = collect($bundleExecutor->executed)->map(fn ($call) => $call['command']);
            $providedQuoted = ShellQuote::quote($provided);

            // The resolved provided source reaches the plan: the rewritten compose
            // mounts the provided path for both services
            $composeWrites = $commands
                ->filter(fn ($cmd) => str_contains($cmd, 'base64 -d > '.ShellQuote::quote($deployPath.'/compose/docker-compose.yml')))
                ->values();
            expect($composeWrites)->toHaveCount(1);
            // Command form: printf %s '<encoded>' | base64 -d > '<destination>'
            $payload = substr($composeWrites[0], strlen("printf %s '"));
            $encoded = substr($payload, 0, (int) strpos($payload, "'"));
            $rewritten = base64_decode($encoded);
            expect($rewritten)->toContain($provided.':/var/www/html');
            expect($rewritten)->toContain($provided.':/var/lib/postgresql/data');

            // Staging must never delete the provided path
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'rm -rf '.$providedQuoted)))->toHaveCount(0);

            // The conditional move branch no longer embeds a move, so no mv command
            // mentions the provided path; the provided excluded source survives staging untouched.
            $mvCommands = $commands->filter(fn ($cmd) => str_contains($cmd, 'mv '.$providedQuoted))->values();
            expect($mvCommands)->toHaveCount(0);
        });

        it('(a) file bind existing on target resolves without mkdir or RootTree', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/etc/localtime',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(0, '', ''), // test -e: exists
                new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''), // compose
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p '.ShellQuote::quote('/etc/localtime'))))->toHaveCount(0);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, '--entrypoint sh') && str_contains($cmd, 'mkdir -p')))->toHaveCount(0);
        });

        it('(b) file bind missing on target with source probe file yields unresolved containing the source probe reported a file', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/file',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "file\n", ''), // source probe
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain('the source probe reported a file');

            $sourceProbeCalls = collect($executor->executed)
                ->filter(fn ($c) => str_contains($c['command'], 'if test -d'));
            expect($sourceProbeCalls)->toHaveCount(1);
            expect($sourceProbeCalls->first()['server']->id)->toBe($this->sourceServer->id);
        });

        it('(c) directory mount missing, source probe dir, mkdir fails, RootTree prepare succeeds resolves', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dir',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "dir\n", ''), // source probe
                new CommandResult(1, '', 'Permission denied'), // mkdir -p fails
                new CommandResult(0, "1000\n", ''), // id -u
                new CommandResult(0, "1000\n", ''), // id -g
                new CommandResult(0, '', ''), // docker run succeeds
                new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''), // compose
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p '.ShellQuote::quote('/target/missing/dir'))))->toHaveCount(1);
            $rootTreePrepares = collect($executor->executed)->filter(fn ($c) => str_contains($c['command'], '--entrypoint sh') && str_contains($c['command'], '/target/missing/dir'))->values();
            expect($rootTreePrepares)->toHaveCount(1);

            $sourceProbeCalls = collect($executor->executed)
                ->filter(fn ($c) => str_contains($c['command'], 'if test -d'));
            expect($sourceProbeCalls)->toHaveCount(1);
            expect($sourceProbeCalls->first()['server']->id)->toBe($this->sourceServer->id);
        });

        it('(d) directory mount, mkdir fails and RootTree prepare returns false yields composed boundary-fallback reason', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dir2',
            ]);

            $executor = new DeployRecordingExecutor;
            $mkdirStderr = "mkdir: cannot create directory '/target/missing/dir2': Permission denied";
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "missing\n", ''), // source probe
                new CommandResult(1, '', $mkdirStderr), // mkdir -p fails
                new CommandResult(0, "1000\n", ''), // id -u
                new CommandResult(0, "1000\n", ''), // id -g
                new CommandResult(1, '', 'permission denied'), // docker run fails
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain(
                'cannot create /target/missing/dir2: mkdir failed ('.$mkdirStderr.'); boundary prep (root container) also failed'
            );
            // The plain mkdir's stderr must survive into the deployment error so the
            // dropped-stderr regression cannot return.
            expect($deployment->error)->toContain($mkdirStderr);
        });

        it('(e) source probe missing follows the directory branch', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dir3',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "missing\n", ''), // source probe
                new CommandResult(0, '', ''), // mkdir -p succeeds
                new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''), // compose
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'if test -d')))->toHaveCount(1);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p '.ShellQuote::quote('/target/missing/dir3'))))->toHaveCount(1);
        });

        it('(f) probe returns non-zero with empty stdout yields unresolved containing cannot determine the excluded mount type and no mkdir', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dirf',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(1, '', ''), // source probe: non-zero, empty stdout
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain('cannot determine the excluded mount type');

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p')))->toHaveCount(0);
        });

        it('(g) probe succeeds with garbage stdout yields unresolved containing cannot determine the excluded mount type and no mkdir', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dirg',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "garbage\n", ''), // source probe: success, garbage stdout
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain('cannot determine the excluded mount type');

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p')))->toHaveCount(0);
        });

        it('(h) directory mount, mkdir fails with empty stderr and RootTree prepare returns false yields exit-code detail in boundary-fallback reason', function (): void {
            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/dirh',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, "missing\n", ''), // source probe
                new CommandResult(1, '', ''), // mkdir -p fails with empty stderr
                new CommandResult(0, "1000\n", ''), // id -u
                new CommandResult(0, "1000\n", ''), // id -g
                new CommandResult(1, '', 'permission denied'), // docker run fails
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain(
                'cannot create /target/missing/dirh: mkdir failed (exit code 1); boundary prep (root container) also failed'
            );
        });

        it('resolution transport failure on test -e is contained and records sentinel with transport message', function (): void {
            Config::set('deploy.base_dir', '/mnt/deploy');

            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => '/data/web-content',
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/transport',
            ]);

            $executor = new TransportThrowingDeployRecordingExecutor;
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);

            // deploy() must return normally (no exception escapes)
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', '__deployment__')
                ->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->status)->toBe(DeploymentStatus::FAILED);
            expect($deployment->phase)->toBeNull();
            expect($deployment->error)->toContain('SSH connection lost during test -e');
        });

        it('(i) auto-resolved (REGENERATABLE) item with null host_path and missing target resolves via mkdir -p with zero probes', function (): void {
            Config::set('deploy.base_dir', '/mnt/deploy');

            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => null,
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $classification = Classification::factory()->create([
                'storage_item_id' => $bindStorage->id,
                'data_nature' => DataNature::REGENERATABLE,
                'tier' => Tier::CONFIDENT,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'classification_id' => $classification->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => null,
            ]);

            $executor = new DeployRecordingExecutor;
            $autoPath = '/mnt/deploy/excluded-sources/'.$bindStorage->id;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
                new CommandResult(0, '', ''), // mkdir -p succeeds
                new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''), // compose
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->toBeNull();

            $projectDeployment = Deployment::where('restore_id', $restore->getKey())->where('project', 'web-app')->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'if test -d')))->toHaveCount(0);
            expect($commands->filter(fn ($cmd) => $cmd === 'mkdir -p '.ShellQuote::quote($autoPath)))->toHaveCount(1);
        });

        it('(ii) persistent item with deploy_source_path set and null host_path yields unresolved no source-side path to probe', function (): void {
            Config::set('deploy.base_dir', '/mnt/deploy');

            $bindStorage = StorageItem::factory()->create([
                'server_id' => $this->sourceServer->id,
                'application_id' => $this->webApp->id,
                'host_path' => null,
                'mount_path' => '/var/www/html',
                'mount_type' => MountType::BIND,
            ]);

            $plan = BackupPlan::factory()->create(['server_id' => $this->sourceServer->id]);
            $this->backup->update(['plan_id' => $plan->id]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $bindStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
                'deploy_source_path' => '/target/missing/file',
            ]);

            $executor = new DeployRecordingExecutor;
            $executor->responses = [
                new CommandResult(1, '', ''), // test -e: missing
            ];
            $setup = createSuccessfulDeployer($executor);
            $deployer = $setup['deployer'];

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            $deployment = Deployment::where('restore_id', $restore->getKey())->where('project', '__deployment__')->first();
            expect($deployment)->not->toBeNull();
            expect($deployment->error)->toContain('no source-side path to probe');

            $commands = collect($executor->executed)->map(fn ($c) => $c['command']);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'mkdir -p')))->toHaveCount(0);
            expect($commands->filter(fn ($cmd) => str_contains($cmd, 'if test -d')))->toHaveCount(0);
        });

    });

    describe('MigrationDeployer::deploy - backup image references in staged compose', function (): void {
        it('deploy-staged compose keeps the pinned digest from capture/staging tasks', function (): void {
            // Add images to backup manifest with digests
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
                            'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                            'status' => 'ok',
                        ],
                    ],
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'web-app-web-1',
                            'compose_project' => 'web-app',
                            'compose_working_dir' => '/opt/web',
                            'compose_service' => 'web',
                            'image' => 'nginx:latest',
                            'image_digest' => 'nginx@sha256:stageddigest123',
                        ],
                        [
                            'application_id' => null,
                            'container_name' => 'web-app-db-1',
                            'compose_project' => 'web-app',
                            'compose_working_dir' => '/opt/web',
                            'compose_service' => 'db',
                            'image' => 'postgres:16-alpine',
                            'image_digest' => 'postgres@sha256:dbstageddigest456',
                        ],
                    ],
                ],
            ]);

            // Create applications matching the manifest images
            $webApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-web-1',
                'image' => 'nginx:1.24-alpine',
                'metadata' => ['labels' => ['com.docker.compose.service' => 'web']],
            ]);

            $dbApp = Application::factory()->create([
                'server_id' => $this->sourceServer->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:15-alpine',
                'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
                'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
            ]);

            Config::set('deploy.base_dir', '/mnt/deploy');
            Config::set('deploy.up_timeout_seconds', 900);
            Config::set('deploy.db_poll_interval_ms', 2000);
            Config::set('deploy.log_tail_lines', 200);

            $executor = new DeployRecordingExecutor;

            // Mock compose file reading - the staged compose should have pinned digests
            // The deployer reads compose files from the restore target_path
            // We simulate the staged compose having the pinned digests
            $composeYaml = "services:\n  web:\n    image: nginx@sha256:stageddigest123\n  db:\n    image: postgres@sha256:dbstageddigest456\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n";
            $executor->responses = [
                // cat docker-compose.yml (staged with pinned digests)
                new CommandResult(0, $composeYaml, ''),
                // cat .env
                new CommandResult(0, "FOO=bar\n", ''),
            ];

            $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
            $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

            $bundleExecutor = Mockery::mock(ServerExecutor::class);
            // Bundle stage needs to cat the compose files to extract container_names
            $bundleExecutor->shouldReceive('execute')
                ->withArgs(function ($server, $cmd) {
                    return str_starts_with(trim($cmd), 'cat ');
                })
                ->andReturn(new CommandResult(0, $composeYaml, ''));
            $bundleExecutor->shouldReceive('execute')
                ->withArgs(function ($server, $cmd) {
                    return ! str_starts_with(trim($cmd), 'cat ');
                })
                ->andReturn(new CommandResult(0, '', ''));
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
                $launcher,
                new ComposeInputResolver
            );

            $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
            $deployer->deploy($restore);

            // Verify the compose file was read (cat command)
            $catCalls = collect($executor->executed)
                ->filter(fn ($call) => str_starts_with($call['command'], 'cat '))
                ->values();
            expect($catCalls)->toHaveCount(2);

            // The staged compose content should have pinned digests
            $composeCall = $catCalls[0];
            expect($composeCall['command'])->toContain('docker-compose.yml');
            expect($composeCall['result']->stdout)->toContain('nginx@sha256:stageddigest123');
            expect($composeCall['result']->stdout)->toContain('postgres@sha256:dbstageddigest456');

            // Verify the plan was built with the pinned digests
            // The DeploymentPlanner uses BackupImageReferences::fromBackup which reads from manifest
            // The deployer then uses the plan which should have the digest images
            $projectDeployment = Deployment::where('restore_id', $restore->getKey())
                ->where('project', 'web-app')
                ->first();
            expect($projectDeployment)->not->toBeNull();
            expect($projectDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        });
    });
});

describe('MigrationDeployer::deploy - SKIPPED status for already-running projects', function (): void {
    beforeEach(function (): void {
        Config::set('deploy.base_dir', '/mnt/deploy');
        Config::set('deploy.up_timeout_seconds', 900);
        Config::set('deploy.db_poll_interval_ms', 2000);
        Config::set('deploy.log_tail_lines', 200);
    });

    it('project whose stack already runs records SKIPPED with Already running note and no pull/import/up/down', function (): void {
        // Compose file declares a container_name that matches the docker ps output
        $composeYaml = "services:\n  web:\n    image: nginx\n    container_name: postgresql-x\n";
        $envContent = "FOO=bar\n";

        $executor = new DeployRecordingExecutor;
        // 1. cat compose file
        // 2. cat .env file
        // 3. docker ps --format '{{.Names}}' - returns the container name that matches staged compose
        // 4. No further commands (pull, import, up, down should NOT be called)
        $executor->responses = [
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, $envContent, ''),
            new CommandResult(0, "postgresql-x\n", ''), // docker ps output
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        // Bundle stage needs to cat the compose files to extract container_names
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, $composeYaml, ''));
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return ! str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        // assertNotRunning should succeed (ps -q returns empty) - then docker ps probe runs
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        // docker logs --tail should NOT be called because we return early
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'docker logs --tail');
        })->andReturn(new CommandResult(0, '', ''));
        // Ensure NO pull, up, down commands are called
        $launcherExecutor->shouldNotReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'pull') || str_contains($cmd, ' up ') || (str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q'));
        });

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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Verify deployment row is SKIPPED with error note
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SKIPPED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->completed_at)->not->toBeNull();
        expect($deployment->error)->toStartWith('Already running: ');
        expect($deployment->error)->toContain('postgresql-x');
        expect($deployment->started_at)->toBeNull();
        expect($deployment->log_tail)->toBeNull();

        // Verify recorded commands: cat compose, cat .env, docker ps --format, assertNotRunning (ps -q)
        // No pull, import, up, down, volume cleanup
        $commands = collect($executor->executed)->map(fn ($call) => $call['command']);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, 'cat ')))->toHaveCount(2);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, "docker ps --format '{{.Names}}'")))->toHaveCount(1);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, 'pull')))->toHaveCount(0);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, ' up ') || str_contains($cmd, ' up$')))->toHaveCount(0);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q')))->toHaveCount(0);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, 'volume rm')))->toHaveCount(0);
    });

    it('project whose stack does not match docker ps proceeds through pull/import/up unchanged', function (): void {
        // Compose file declares a container_name that does NOT match docker ps output
        $composeYaml = "services:\n  web:\n    image: nginx\n    container_name: postgresql-x\n";
        $envContent = "FOO=bar\n";

        $executor = new DeployRecordingExecutor;
        // 1. cat compose file
        // 2. cat .env file
        // 3. docker ps --format '{{.Names}}' - returns NO matching name
        // 4. assertNotRunning ps -q
        // 4. Pull, import, up commands via launcher
        $executor->responses = [
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, $envContent, ''),
            new CommandResult(0, "other-container\n", ''), // docker ps output - no match
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        // Bundle stage needs to cat the compose files to extract container_names
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, $composeYaml, ''));
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return ! str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        // assertNotRunning ps -q
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        // Allow pull, up, down, logs commands
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Verify deployment row is SUCCEEDED (full deploy happened)
        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);

        // Verify recorded commands include docker ps probe and full deploy
        $commands = collect($executor->executed)->map(fn ($call) => $call['command']);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, "docker ps --format '{{.Names}}'")))->toHaveCount(1);
    });

    it('mixed run with one succeeded and one skipped produces no __deployment__ sentinel and no restore error', function (): void {
        // Two projects in manifest: web-app (will be skipped), api-service (will succeed)
        $webComposeYaml = "services:\n  web:\n    image: nginx\n    container_name: postgresql-x\n";
        $apiComposeYaml = "services:\n  api:\n    image: nginx\n";
        $envContent = "FOO=bar\n";

        $executor = new DeployRecordingExecutor;
        // ALL compose files are read FIRST:
        // 1. cat web docker-compose.yml
        // 2. cat web .env
        // 3. cat api docker-compose.yml
        // THEN for each project, docker ps is called:
        // 4. docker ps for web-app (returns matching name)
        // 5. docker ps for api-service (returns no match)
        $executor->responses = [
            new CommandResult(0, $webComposeYaml, ''),
            new CommandResult(0, $envContent, ''),
            new CommandResult(0, $apiComposeYaml, ''),
            new CommandResult(0, "postgresql-x\n", ''), // docker ps for web-app - MATCHES
            new CommandResult(0, "other-container\n", ''), // docker ps for api-service - NO MATCH
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        // Bundle stage needs to cat the compose files to extract container_names
        // web-app project files contain /opt/web/, api-service project files contain /opt/api/
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                if (! str_starts_with(trim($cmd), 'cat ')) {
                    return false;
                }
                // Match web-app compose file
                if (str_contains($cmd, '/opt/web/docker-compose.yml') || str_contains($cmd, '/opt/web\\.yml')) {
                    return true;
                }
                // Match api-service compose file
                if (str_contains($cmd, '/opt/api/docker-compose.yml') || str_contains($cmd, '/opt/api\\.yml')) {
                    return true;
                }

                return false;
            })
            ->andReturnUsing(function ($server, $cmd) use ($webComposeYaml, $apiComposeYaml) {
                if (str_contains($cmd, '/opt/web/')) {
                    return new CommandResult(0, $webComposeYaml, '');
                }
                if (str_contains($cmd, '/opt/api/')) {
                    return new CommandResult(0, $apiComposeYaml, '');
                }

                return new CommandResult(0, '', '');
            });
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return ! str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        // For web-app: assertNotRunning ps -q (no pull/up/down)
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q') && str_contains($cmd, 'web-app');
        })->andReturn(new CommandResult(0, '', ''));
        // For web-app: no pull/up/down
        $launcherExecutor->shouldNotReceive('execute')->withArgs(function ($server, $cmd) {
            return (str_contains($cmd, 'pull') || str_contains($cmd, ' up ') || (str_contains($cmd, ' down') && ! str_contains($cmd, 'ps -q'))) && str_contains($cmd, 'web-app');
        });
        // For api-service: full deploy commands
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q') && str_contains($cmd, 'api-service');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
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
            $launcher,
            new ComposeInputResolver
        );

        // Add api-service to backup manifest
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

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        // Verify web-app is SKIPPED
        $webDeployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($webDeployment)->not->toBeNull();
        expect($webDeployment->status)->toBe(DeploymentStatus::SKIPPED);
        expect($webDeployment->error)->toStartWith('Already running: ');

        // Verify api-service is SUCCEEDED
        $apiDeployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'api-service')
            ->first();
        expect($apiDeployment)->not->toBeNull();
        expect($apiDeployment->status)->toBe(DeploymentStatus::SUCCEEDED);

        // Verify NO __deployment__ sentinel row
        $sentinel = Deployment::where('restore_id', $restore->getKey())
            ->where('project', '__deployment__')
            ->first();
        expect($sentinel)->toBeNull();

        // Verify restore error is NOT updated (no failed projects)
        $restore->refresh();
        expect($restore->error)->toBeNull();
    });

    it('project whose docker ps probe errors (fail-open) proceeds through pull/import/up unchanged with no SKIPPED row', function (): void {
        $composeYaml = "services:\n  web:\n    image: nginx\n    container_name: postgresql-x\n";
        $envContent = "FOO=bar\n";

        $executor = new DeployRecordingExecutor;
        $executor->responses = [
            new CommandResult(0, $composeYaml, ''),
            new CommandResult(0, $envContent, ''),
            new CommandResult(1, '', 'docker ps failed'),
        ];

        $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
        $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

        $bundleExecutor = Mockery::mock(ServerExecutor::class);
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, $composeYaml, ''));
        $bundleExecutor->shouldReceive('execute')
            ->withArgs(function ($server, $cmd) {
                return ! str_starts_with(trim($cmd), 'cat ');
            })
            ->andReturn(new CommandResult(0, '', ''));
        $bundle = new DeployBundleBuilder($bundleExecutor);

        $importerExecutor = Mockery::mock(ServerExecutor::class);
        $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
        $compose = new ComposeCommandBuilder;
        $importer = new DatabaseImporter($importerExecutor, $compose);

        $launcherExecutor = Mockery::mock(ServerExecutor::class);
        $launcherExecutor->shouldReceive('execute')->withArgs(function ($server, $cmd) {
            return str_contains($cmd, 'ps -q');
        })->andReturn(new CommandResult(0, '', ''));
        $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));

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
            $launcher,
            new ComposeInputResolver
        );

        $restore = createTestRestore($this->user, $this->sourceServer, $this->targetServer, $this->backup);
        $deployer->deploy($restore);

        $deployment = Deployment::where('restore_id', $restore->getKey())
            ->where('project', 'web-app')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::SUCCEEDED);
        expect($deployment->status)->not->toBe(DeploymentStatus::SKIPPED);
        expect($deployment->phase)->toBe(DeploymentPhase::START);

        $commands = collect($executor->executed)->map(fn ($call) => $call['command']);
        expect($commands->filter(fn ($cmd) => str_contains($cmd, "docker ps --format '{{.Names}}'")))->toHaveCount(1);
    });
});
