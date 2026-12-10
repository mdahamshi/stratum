<?php

ini_set('memory_limit', '1G');

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\DestinationConnectionTester;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\VerificationCadence;
use App\Services\Verification\VerificationRunLifecycle;
use Mockery\MockInterface;

/**
 * Bind a tester double that answers $result and records every (server,
 * destination) pair it was handed into $calls.
 *
 * @param  list<array{server: Server, destination: BackupDestination}>  $calls
 */
function bindProbeTester(DestinationCheckResult $result, array &$calls): MockInterface
{
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')
        ->andReturnUsing(function (Server $server, BackupDestination $destination) use ($result, &$calls): DestinationCheckResult {
            $calls[] = ['server' => $server, 'destination' => $destination];

            return $result;
        });

    app()->instance(DestinationConnectionTester::class, $tester);

    return $tester;
}

/**
 * Model the engine's post-dump lockdown command.
 *
 * The moment a dump sidecar exits successfully, DatabaseDumpEngine chmods the
 * dump file to 0600 so it is owner-only for the rest of its life on the target
 * host. Canned executors answer this command with success here so their strict
 * dispatch tables model the new member of the dump sequence instead of tripping
 * their "Unexpected command" guard.
 */
function isDumpChmodCommand(string $command): bool
{
    return preg_match("/^chmod 0600 '.+\\.dump'$/", $command) === 1;
}

/**
 * Canned ServerExecutor covering the whole verified-restore-test command surface
 * (restic snapshots + restore containers, the scratch container lifecycle, the
 * free-space probe and the scratch-tree housekeeping).
 *
 * Lives here, not in a single feature file, because the restore-test path is
 * driven from more than one: a top-level function declared in a test file is
 * process-global in Pest, but only once that file has been loaded — so a helper
 * that a sibling file depends on breaks whenever either file is run on its own.
 *
 * @param  array{snapshot_paths?: list<string>, snapshot_logs?: string, health_inspects?: list<array{stdout: string}>, health_timeout?: bool, health_starting_timeout?: bool, free_bytes?: int|null, sweep_listing?: string, scratch_launch_stderr?: string|null, scratch_launch_timeout?: bool, scratch_logs?: string}  $overrides
 */
function jobCannedRestoreTestExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
    array &$disconnected = [],
): ServerExecutor {
    $snapshotPaths = $overrides['snapshot_paths'] ?? ['/srv/jellyfin', '/var/lib/postgresql/data', '/var/tmp/stratum/1/1/dumps'];
    $snapshotLogs = $overrides['snapshot_logs'] ?? json_encode([['id' => 'abc123', 'paths' => $snapshotPaths]]);

    $healthInspects = $overrides['health_inspects'] ?? [
        ['stdout' => '{"Running":true,"Health":{"Status":"healthy"}}'],
    ];
    $healthTimeout = $overrides['health_timeout'] ?? false;
    $healthStartingTimeout = $overrides['health_starting_timeout'] ?? false;

    // Free bytes reported by the `df -Pk` pre-restore guard. null = the probe
    // is unreadable (df fails), which the runner must treat as "cannot prove"
    // rather than "no space".
    $freeBytes = array_key_exists('free_bytes', $overrides) ? $overrides['free_bytes'] : 107374182400;

    // Newline-separated paths the retention sweep's `find` reports as expired.
    $sweepListing = $overrides['sweep_listing'] ?? '';

    // Scratch-container launch failure (optional): when set, `docker run -d`
    // for the scratch container returns non-zero with the supplied stderr.
    $scratchLaunchStderr = $overrides['scratch_launch_stderr'] ?? null;
    $scratchLaunchFailed = is_string($scratchLaunchStderr) && $scratchLaunchStderr !== '';

    // Scratch-container launch timeout (optional): when set, `docker run -d`
    // for the scratch container throws a TimeoutException.
    $scratchLaunchTimeout = (bool) ($overrides['scratch_launch_timeout'] ?? false);
    $scratchLaunchError = $scratchLaunchFailed ? $scratchLaunchStderr : null;

    // Scratch-container launch connection failure (optional): when set,
    // `docker run -d` for the scratch container throws a ConnectionException.
    $scratchLaunchConnectionFailure = (bool) ($overrides['scratch_launch_connection_failure'] ?? false);

    // Snapshots launch connection failure (optional): when set, the restic
    // snapshots container launch throws a ConnectionException.
    $snapshotConnectionFailure = (bool) ($overrides['snapshot_connection_failure'] ?? false);

    // Scratch-container logs for captureContainer (optional): when set,
    // `docker logs --tail 200` for the scratch container returns this output.
    $scratchLogs = $overrides['scratch_logs'] ?? '';

    // Image preflight overrides for the scratch container image.
    $imageMissing = false;
    $pullFailed = false;
    $pullError = 'docker: Error response from daemon: pull access denied';
    foreach ($overrides as $key => $value) {
        $lower = strtolower((string) $key);
        if (str_contains($lower, 'missing') || str_contains($lower, 'inspect_fail')) {
            if ($value) {
                $imageMissing = true;
            }
        }
        if (str_contains($lower, 'pull') && (str_contains($lower, 'fail') || str_contains($lower, 'error'))) {
            if (is_string($value) && $value !== '') {
                $pullFailed = true;
                $pullError = $value;
            } elseif ($value) {
                $pullFailed = true;
            }
        }
    }
    $healthCallCount = 0;
    $restorePollCount = 0;
    $snapPollCount = 0;

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeoutSeconds = null) use (&$executed, $snapshotLogs, &$healthInspects, $healthTimeout, $healthStartingTimeout, $freeBytes, $sweepListing, $scratchLaunchFailed, $scratchLaunchError, $scratchLaunchTimeout, $scratchLaunchConnectionFailure, $snapshotConnectionFailure, $imageMissing, $pullFailed, $pullError, $scratchLogs, &$healthCallCount, &$restorePollCount, &$snapPollCount): CommandResult {
            $executed[] = $command;

            // --- Restic snapshots container lifecycle ---

            // docker rm -f stratum-restic-snap-* (pre-cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                if ($snapshotConnectionFailure) {
                    throw new ConnectionException('SSH connection to host failed');
                }

                return new CommandResult(0, 'snap-container-id');
            }

            // docker inspect for snapshots container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-snap-')) {
                $snapPollCount++;
                if ($snapPollCount === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $snapshotLogs);
            }

            // --- Restic restore container lifecycle ---

            // docker rm -f stratum-restic-restore-* (pre-cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, '');
            }

            // restic restore launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore') && str_contains($command, '--target')) {
                return new CommandResult(0, 'restore-container-id');
            }

            // docker inspect for restore container
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-restore-')) {
                $restorePollCount++;
                if ($restorePollCount === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for restore container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, 'restore finished');
            }

            // --- Scratch container lifecycle ---

            // docker image inspect preflight for the scratch image
            if (str_contains($command, 'docker image inspect')) {
                if ($imageMissing) {
                    return new CommandResult(1, '', 'No such image: ...');
                }

                return new CommandResult(0, '[]');
            }

            // docker pull preflight for the scratch image
            if (str_contains($command, 'docker pull')) {
                if ($pullFailed) {
                    return new CommandResult(1, '', $pullError);
                }

                return new CommandResult(0, 'pulled');
            }

            // docker rm -f stratum-restore-test-* (pre-cleanup and final cleanup)
            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restore-test-')) {
                return new CommandResult(0, '');
            }

            // docker run -d --name stratum-restore-test-* (launch scratch)
            if (str_contains($command, 'docker run -d') && str_contains($command, 'stratum-restore-test-')) {
                if ($scratchLaunchConnectionFailure) {
                    throw new ConnectionException('SSH connection to host failed');
                }

                if ($scratchLaunchTimeout) {
                    throw new TimeoutException('SSH command timed out: docker run -d --name test-container alpine sleep 1');
                }

                if ($scratchLaunchFailed) {
                    return new CommandResult(1, '', $scratchLaunchError ?? 'docker: Error response from daemon: launch failed');
                }

                return new CommandResult(0, 'scratch-container-id');
            }

            // docker inspect for scratch container (health poll)
            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restore-test-')) {
                if ($healthTimeout) {
                    // Always running, no health check → outer timeout
                    return new CommandResult(0, '{"Running":true}');
                }

                if ($healthStartingTimeout) {
                    // Always running, health stuck in starting → outer timeout
                    return new CommandResult(0, '{"Running":true,"Health":{"Status":"starting"}}');
                }

                if (isset($healthInspects[$healthCallCount])) {
                    $result = $healthInspects[$healthCallCount];
                    $healthCallCount++;

                    return new CommandResult(0, $result['stdout']);
                }

                // Default: healthy on second call
                $healthCallCount++;

                return new CommandResult(0, '{"Running":true,"Health":{"Status":"healthy"}}');
            }

            // docker logs --tail 200 for scratch container (log capture on failure)
            if (str_contains($command, 'docker logs --tail 200') && str_contains($command, 'stratum-restore-test-')) {
                return new CommandResult(0, $scratchLogs);
            }

            // --- Scratch tree housekeeping ---

            // df -Pk free-space probe on the scratch base dir
            if (str_contains($command, 'df -Pk')) {
                if ($freeBytes === null) {
                    return new CommandResult(1, '', 'df: cannot read file system state');
                }

                $availableKb = intdiv($freeBytes, 1024);

                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 {$availableKb}      22% /\n");
            }

            // find for the retention sweep — lists expired scratch trees
            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, $sweepListing);
            }

            // docker removal of a scratch tree (teardown or sweep)
            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            // SSH user id probes used to chown the scratch top levels.
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            // Best-effort root-container preparation of the scratch target.
            if (str_contains($command, 'docker run --rm') && str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class))
        ->andReturnUsing(function (Server $srv) use (&$disconnected): void {
            $disconnected[] = $srv;
        });

    return $executor;
}

/**
 * Create standard fixtures: server, destination, COMPLETED backup with
 * snapshot, application with image.
 */
function jobCreateServerFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
    ]);

    return [$server, $destination, $backup, $application];
}

/**
 * Recording executor that wraps a real executor and records prepare/remove calls
 * by intercepting the execute commands RootTree sends.
 *
 * This allows a real RootTree to be used while recording high-level calls
 * instead of raw command strings.
 */
final class RootTreeRecordingExecutor implements ServerExecutor
{
    /** @var array<int, array{method: string, server: Server, path: string}> */
    public array $rootTreeCalls = [];

    public function __construct(
        private readonly ServerExecutor $inner,
    ) {}

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        // Detect RootTree prepare/remove calls by command pattern
        if (str_contains($command, '--entrypoint sh') && str_contains($command, 'mkdir -p')) {
            // Extract path from command: ... mkdir -p 'PATH' && chown ...
            // Handle shell-escaped quotes: '\'' represents a literal ' inside single quotes
            if (preg_match("/mkdir -p '((?:[^']|'\\\\'')+)'/", $command, $matches)) {
                // Unescape shell quotes: '\'' -> '
                $path = str_replace("'\\''", "'", $matches[1]);
                $this->rootTreeCalls[] = ['method' => 'prepare', 'server' => $server, 'path' => $path];
            }
        } elseif (str_contains($command, '--entrypoint rm')) {
            // Extract path from command: ... --entrypoint rm ... -rf 'PATH'
            // Handle shell-escaped quotes: '\'' represents a literal ' inside single quotes
            if (preg_match("/-rf '((?:[^']|'\\\\'')+)'/", $command, $matches)) {
                // Unescape shell quotes: '\'' -> '
                $path = str_replace("'\\''", "'", $matches[1]);
                $this->rootTreeCalls[] = ['method' => 'remove', 'server' => $server, 'path' => $path];
            }
        }

        return $this->inner->execute($server, $command, $timeoutSeconds);
    }

    public function disconnect(Server $server): void
    {
        $this->inner->disconnect($server);
    }
}

/**
 * Build a recording RootTree by wrapping the executor with a RootTreeRecordingExecutor.
 * Returns both the RootTree and the RootTreeRecordingExecutor for test assertions.
 *
 * @return array{RootTree, RootTreeRecordingExecutor}
 */
function recordingRootTree(ServerExecutor $executor): array
{
    $recordingExecutor = new RootTreeRecordingExecutor($executor);
    $rootTree = new RootTree($recordingExecutor);

    return [$rootTree, $recordingExecutor];
}

/**
 * Build a fully wired RestoreTestRunner with the canned executor.
 */
function jobMakeRunner(Server $server, array &$executed, array $overrides = [], array &$disconnected = []): RestoreTestRunner
{
    $executor = jobCannedRestoreTestExecutor($server, $executed, $overrides, $disconnected);

    // Create a recording RootTree by wrapping the executor
    [$recordingRootTree, $recordingExecutor] = recordingRootTree($executor);

    return new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $recordingRootTree),
        new RestoreTreeRetention($executor, $recordingRootTree),
        app(AuditLogger::class),
        makeCalculator(),
        new RestoreTestSubjectSelector,
        rootTree: $recordingRootTree,
    );
}

/**
 * Build a real RecoveryScoreCalculator.
 */
function makeCalculator(): RecoveryScoreCalculator
{
    return new RecoveryScoreCalculator(
        app(VerificationCadence::class),
    );
}

/**
 * Create the standard test fixtures: server, destination, plan, app, storageItem, planItem
 */
function createBackupTestFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
    ]);
    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data',
        'host_path' => '/mnt/data/test-app',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
    ]);
    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 100, // 100MB
    ]);

    return [$server, $destination, $plan, $app, $storageItem, $planItem];
}

/**
 * Create the standard fixtures: server, destination, COMPLETED backup with a
 * snapshot, and a QUEUED restore row.
 */
function createRestorableFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => ['db_dumps' => [['status' => 'ok']]],
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'target_path' => null,
    ]);

    return [$server, $destination, $backup, $restore];
}

/**
 * Returns a closure that matches a Server by ID for use with Mockery::on().
 */
function serverMatches(Server $expected): Closure
{
    return fn (Server $actual): bool => $actual->id === $expected->id;
}

/**
 * Create the standard fixtures: server, destination, COMPLETED backup with
 * snapshot, application with image, and a QUEUED verification run.
 */
function createRestoreTestFixtures(): array
{
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/jellyfin:latest',
        'container_name' => 'jellyfin',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    // Create a storage item with PERSISTENT classification and docker_volume_name
    // to make it the owning app for the restore test
    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-db',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/jellyfin-db/_data',
        'docker_volume_name' => 'jellyfin-db',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024, // 1GB
    ]);

    Classification::factory()->create([
        'storage_item_id' => $storageItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: postgresql:/var/lib/postgresql/data',
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'rto_seconds' => null,
    ]);

    return [$server, $destination, $backup, $application, $run];
}

/**
 * Create full report fixture with all data (persistent, derived, unresolved).
 */
function createFullFixture(Server $server): void
{
    $application = Application::factory()->create(['server_id' => $server->id]);

    $persistentItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
        'host_path' => '/var/lib/persistent',
    ]);
    $persistentClassification = Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
    ]);

    $derivedItem = StorageItem::factory()->forApplication($application, 'derived_data', '/var/lib/derived')->create([
        'host_path' => '/var/lib/derived',
    ]);
    $derivedClassification = Classification::factory()->create([
        'storage_item_id' => $derivedItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $unresolvedItem = StorageItem::factory()->forApplication($application, 'unresolved_data', '/var/lib/unresolved')->create([
        'host_path' => '/var/lib/unresolved',
    ]);
    $unresolvedClassification = Classification::factory()->create([
        'storage_item_id' => $unresolvedItem->id,
        'data_nature' => DataNature::UNRESOLVED,
        'tier' => Tier::UNKNOWN,
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $persistentItem->id,
        'classification_id' => $persistentClassification->id,
        'policy' => Policy::REQUIRED,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $derivedItem->id,
        'classification_id' => $derivedClassification->id,
        'policy' => Policy::EXCLUDE,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
        'manifest' => [
            'db_dumps' => [['status' => 'ok']],
            'snapshot' => ['bytes_added' => 1024, 'stored_bytes' => 1024, 'total_bytes' => 2048],
            'snapshot_paths' => ['/var/lib/persistent'],
        ],
    ]);

    $restoreTest = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subHour()->subMinutes(30),
        'completed_at' => now()->subHour(),
        'rto_seconds' => 1800,
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $server->id,
        'verification_run_id' => $restoreTest->id,
        'backup_completed_score' => 20,
        'db_dump_integrity_score' => 20,
        'persistent_volumes_score' => 20,
        'derived_excluded_score' => 10,
        'restore_safety_score' => 10,
        'verified_restore_score' => 20,
        'staleness_capped' => false,
        'unknown_data_penalty' => 0,
        'total' => 100,
        'calculated_at' => now(),
    ]);
}

/**
 * Create minimal fixture - no RecoveryScore row (tests omission of score key).
 */
function createMinimalFixture(Server $server): void
{
    // No RecoveryScore row - tests omission of score key
}

/**
 * Create a parametrized fixture for snapshot-divergence limitation tests.
 *
 * @param  int  $derivedCount  Number of derived StorageItems to create (default 2)
 * @param  array  $snapshotPaths  Paths present in the backup snapshot (default: only persistent)
 * @param  bool  $withBackup  Whether to create a Backup row (default true)
 * @param  bool  $withRestoreTest  Whether to create VerificationRun + RecoveryScore (default true)
 * @param  int  $persistentCount  Number of persistent StorageItems (default 1)
 * @return array{0: Report, 1: array}
 */
function createDivergenceFixture(
    Server $server,
    int $derivedCount = 2,
    array $snapshotPaths = ['/var/lib/persistent'],
    bool $withBackup = true,
    bool $withRestoreTest = true,
    int $persistentCount = 1
): array {
    $application = Application::factory()->create(['server_id' => $server->id]);

    // Persistent items
    $persistentItems = [];
    $persistentClassifications = [];
    for ($i = 0; $i < $persistentCount; $i++) {
        $item = StorageItem::factory()->forApplication($application, "persistent_data_{$i}", "/var/lib/persistent_{$i}")->create([
            'host_path' => "/var/lib/persistent_{$i}",
        ]);
        $classification = Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::EXPLICIT,
        ]);
        $persistentItems[] = $item;
        $persistentClassifications[] = $classification;
    }

    // Derived items
    $derivedItems = [];
    $derivedClassifications = [];
    for ($i = 0; $i < $derivedCount; $i++) {
        $item = StorageItem::factory()->forApplication($application, "derived_data{$i}", "/var/lib/derived{$i}")->create([
            'host_path' => "/var/lib/derived{$i}",
        ]);
        $classification = Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
        ]);
        $derivedItems[] = $item;
        $derivedClassifications[] = $classification;
    }

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);

    // Persistent plan items (REQUIRED)
    foreach ($persistentItems as $index => $item) {
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $item->id,
            'classification_id' => $persistentClassifications[$index]->id,
            'policy' => Policy::REQUIRED,
        ]);
    }

    // Derived plan items (EXCLUDE)
    foreach ($derivedItems as $index => $item) {
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'storage_item_id' => $item->id,
            'classification_id' => $derivedClassifications[$index]->id,
            'policy' => Policy::EXCLUDE,
        ]);
    }

    $backup = null;
    if ($withBackup) {
        $backup = Backup::factory()->create([
            'server_id' => $server->id,
            'plan_id' => $plan->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subHour(),
            'manifest' => [
                'db_dumps' => [['status' => 'ok']],
                'snapshot' => ['bytes_added' => 1024, 'stored_bytes' => 1024, 'total_bytes' => 2048],
                'snapshot_paths' => $snapshotPaths,
            ],
        ]);
    }

    if ($withRestoreTest) {
        $restoreTest = VerificationRun::factory()->create([
            'server_id' => $server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'started_at' => now()->subHour()->subMinutes(30),
            'completed_at' => now()->subHour(),
            'rto_seconds' => 1800,
        ]);

        RecoveryScore::factory()->create([
            'server_id' => $server->id,
            'verification_run_id' => $restoreTest->id,
            'backup_completed_score' => 20,
            'db_dump_integrity_score' => 20,
            'persistent_volumes_score' => 20,
            'derived_excluded_score' => 10,
            'restore_safety_score' => 10,
            'verified_restore_score' => 20,
            'staleness_capped' => false,
            'unknown_data_penalty' => 0,
            'total' => 100,
            'calculated_at' => now(),
        ]);
    }

    $builder = new ReportSnapshotBuilder(
        app(RecoveryScoreCalculator::class),
        app(VerificationCadence::class)
    );
    $report = $builder->build($server);

    return [$report, $report->payload];
}

/**
 * Canned ServerExecutor for restic dump via RemoteContainerProbe.
 */
function cannedDumpExecutor(array &$executed, array &$servers = [], array $overrides = []): ServerExecutor
{
    $config = array_merge([
        'dump_launch' => new CommandResult(0, 'dump-container-id'),
        'dump_state_running' => '{"Running":true,"ExitCode":0}',
        'dump_state_stopped' => '{"Running":false,"ExitCode":0}',
        'dump_logs' => '',
        'dump_launch_stderr' => null,
        'dump_logs_by_path' => [],
    ], $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $currentLaunchCommand = null;

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$servers, &$currentLaunchCommand): CommandResult {
            $executed[] = $command;
            $servers[] = $srv->id ?? $srv->getKey();

            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, ' dump ')) {
                if ($config['dump_launch_stderr'] !== null) {
                    return new CommandResult(1, '', $config['dump_launch_stderr']);
                }
                $currentLaunchCommand = $command;

                return $config['dump_launch'];
            }

            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;

                return new CommandResult(0, $dumpPoll === 1 ? $config['dump_state_running'] : $config['dump_state_stopped']);
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-dump-')) {
                foreach (($config['dump_logs_by_path'] ?? []) as $needle => $content) {
                    if (is_string($needle) && str_contains((string) $currentLaunchCommand, $needle)) {
                        return new CommandResult(0, $content);
                    }
                }

                return new CommandResult(0, $config['dump_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Build a canned ServerExecutor for restore operations.
 *
 * `$before` lets a test intercept a command before the default matcher runs
 * (return a CommandResult to short-circuit, or null to fall through).
 */
function cannedRestoreExecutor(
    Server $server,
    array $snapshotPaths,
    array &$executed,
    array $overrides = [],
    ?Closure $before = null,
    bool $expectDisconnectOnce = false,
): array {
    $defaults = [
        // docker rm -f cleanup
        'docker_rm' => new CommandResult(0, ''),
        // restic snapshots launch
        'snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        'snapshots_logs' => json_encode([['id' => 'abc123', 'paths' => array_values($snapshotPaths)]]),
        // restic restore launch
        'restore_launch' => new CommandResult(0, 'restore-container-id'),
        // docker inspect state (first call running, then stopped)
        'snapshots_state_running' => '{"Running":true,"ExitCode":0}',
        'snapshots_state_stopped' => '{"Running":false,"ExitCode":0}',
        'restore_state_running' => '{"Running":true,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":false,"ExitCode":0}',
        // docker logs
        'snapshots_logs_result' => null, // null → built from snapshots_logs
        'restore_logs' => 'restore finished',
        // restic ls (explicit-path snapshot validation) — a detached container
        'ls_launch' => new CommandResult(0, 'ls-container-id'),
        'ls_state_running' => '{"Running":true,"ExitCode":0}',
        'ls_state_stopped' => '{"Running":false,"ExitCode":0}',
        'ls_logs' => '',
    ];

    $config = array_merge($defaults, $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, $before, &$executed): CommandResult {
            $executed[] = $command;

            if ($before !== null) {
                $response = $before($command);
                if ($response instanceof CommandResult) {
                    return $response;
                }
            }

            // RootTree prepare (uid/gid probes + root-container boundary)
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            // restic cache dir creation before an ls probe
            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // df -Pk free-space probe (generous by default)
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // docker rm -f cleanup
            if (str_starts_with($command, 'docker rm -f')) {
                return $config['docker_rm'];
            }

            // RootTree prepare (uid/gid probes + root-container boundary)
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            // df -Pk free-space probe (generous by default)
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // rm -rf of a restored tree (retention teardown)
            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, "snapshots --summary 'abc123' --json")) {
                return $config['snapshots_launch'];
            }

            // restic ls launch (explicit-path parent-directory probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, ' ls ')) {
                return $config['ls_launch'];
            }

            // docker inspect state for the ls container (first running, then stopped)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-ls-')) {
                static $lsPoll = 0;
                $lsPoll++;

                return new CommandResult(0, $lsPoll === 1 ? $config['ls_state_running'] : $config['ls_state_stopped']);
            }

            // docker logs (capped read) for the ls container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-ls-')) {
                return new CommandResult(0, $config['ls_logs']);
            }

            // docker inspect state for snapshots container (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, $config['snapshots_state_running']);
                }

                return new CommandResult(0, $config['snapshots_state_stopped']);
            }

            // docker logs for snapshots container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['snapshots_logs_result'] ?? $config['snapshots_logs']);
            }

            // restic restore launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore --json abc123')) {
                return $config['restore_launch'];
            }

            // docker inspect state for restore container (polling) — first running, then stopped
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-restore-')) {
                static $restorePoll = 0;
                $restorePoll++;
                if ($restorePoll === 1) {
                    return new CommandResult(0, $config['restore_state_running']);
                }

                return new CommandResult(0, $config['restore_state_stopped']);
            }

            // docker logs for restore container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, $config['restore_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    if ($expectDisconnectOnce) {
        $executor->shouldReceive('disconnect')
            ->once()
            ->with($server);
    } else {
        $executor->shouldReceive('disconnect')
            ->zeroOrMoreTimes()
            ->with(Mockery::type(Server::class));
    }

    return [$executor];
}

/**
 * Build a canned ServerExecutor for backup operations.
 */
function cannedBackupExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
    bool $expectDisconnectOnce = true,
): array {
    $defaults = [
        // docker ps -q
        'docker_ps' => '',
        // docker inspect --format '{{json .}}'
        'docker_inspect' => '',
        // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
        'image_inspect' => '',
        // docker rm -f (cleanup)
        'docker_rm' => new CommandResult(0, ''),
        // RootTree root-container boundary commands (prepare/move/remove) — a prepare failure fails the run
        'root_tree_prepare' => new CommandResult(0, ''),
        // restic cat config (probe) — docker launch succeeds; exit code comes from poll
        'restic_cat_config' => new CommandResult(0, 'probe-container-id'),
        // restic init — docker launch succeeds; exit code comes from poll
        'restic_init' => new CommandResult(0, 'init-container-id'),
        // restic backup launch
        'restic_backup_launch' => new CommandResult(0, 'container-id-123'),
        // restic stats launch (for snapshotFootprint)
        'restic_stats_launch' => new CommandResult(0, 'stats-container-id'),
        // docker inspect state (polling - first call running, second stopped)
        'docker_inspect_state_running' => '{"Running":true,"ExitCode":0}',
        'docker_inspect_state_stopped' => '{"Running":false,"ExitCode":0}',
        // probe container poll stopped state (non-zero triggers init)
        'docker_inspect_probe_state_stopped' => '{"Running":false,"ExitCode":1}',
        // init container poll stopped state (zero means init succeeded)
        'docker_inspect_init_state_stopped' => '{"Running":false,"ExitCode":0}',
        // docker logs for backup container
        'docker_logs' => <<<'JSON'
{"message_type":"status","total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON,
        // docker logs for stats container
        'docker_restic_stats_logs' => '{}',
        // docker rm -f (cleanup restic container)
        'restic_cleanup' => new CommandResult(0, ''),
        // restic snapshots launch
        'restic_snapshots_launch' => new CommandResult(0, 'snapshots-container-id'),
        // docker logs for snapshots
        'docker_snapshots_logs' => '[]',
        // docker rm -f snapshots container
        'snapshots_cleanup' => new CommandResult(0, ''),
        // staging dir cleanup
        'staging_cleanup' => new CommandResult(0, ''),
        // compose staging dir mkdir (base dir) — a failure fails the run
        'compose_mkdir' => new CommandResult(0, ''),
        // Debug knobs (default off): make the SECOND poll round trip of the dump
        // container / the restic backup container throw TimeoutException, the way
        // a flaky SSH session does. The poll loops catch it and retry, so the run
        // still completes — but only if the heartbeat lands on that iteration too.
        'dump_poll_times_out_once' => false,
        'restic_poll_times_out_once' => false,
        // integrity check (stratum-integrity-) — pg_restore --list sidecar
        'integrity_poll_running' => '{"Running":true,"ExitCode":0}',
        'integrity_poll_stopped' => '{"Running":false,"ExitCode":0}',
    ];

    $config = array_merge($defaults, $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // RootTree prepare (uid/gid probes + root-container boundary)
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return $config['root_tree_prepare'];
            }

            // docker ps -q
            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }

            // docker run -d for dump containers (must come before generic docker inspect)
            if (str_starts_with($command, 'docker run -d --name stratum-dump-')) {
                return new CommandResult(0, 'dump-container-id');
            }

            // docker inspect state for dump container (polling) - must come before generic docker inspect
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-dump-')) {
                static $dumpPoll = 0;
                $dumpPoll++;
                if ($config['dump_poll_never_exits'] ?? false) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                if ($config['dump_poll_times_out_once'] ?? false) {
                    // Poll 1: running. Poll 2: the SSH session drops. Poll 3: stopped.
                    if ($dumpPoll === 2) {
                        throw new TimeoutException('SSH command timed out: '.$command);
                    }

                    return new CommandResult(0, '{"Running":'.($dumpPoll === 1 ? 'true' : 'false').',"ExitCode":0}');
                }

                if ($dumpPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for dump container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-dump-')) {
                return new CommandResult(0, '');
            }

            // test -f for dump file verification
            if (str_contains($command, 'test -f') && str_contains($command, '.dump')) {
                return new CommandResult(0, "OK\n");
            }

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            // docker rm -f for dump containers
            if (str_starts_with($command, 'docker rm -f stratum-dump-')) {
                return $config['docker_rm'];
            }

            // docker rm -f for integrity check containers (pre-launch cleanup)
            if (str_starts_with($command, 'docker rm -f stratum-integrity-')) {
                return $config['docker_rm'];
            }

            // docker run -d for integrity check containers (pg_restore --list sidecar)
            if (str_starts_with($command, 'docker run -d --name stratum-integrity-')) {
                return new CommandResult(0, 'integrity-container-id');
            }

            // docker inspect state for integrity check containers (polling) - must come before generic docker inspect
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-integrity-')) {
                static $cannedIntegrityPoll = 0;
                $cannedIntegrityPoll++;
                if ($cannedIntegrityPoll === 1) {
                    return new CommandResult(0, $config['integrity_poll_running']);
                }

                return new CommandResult(0, $config['integrity_poll_stopped']);
            }

            // docker logs for integrity check containers
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-integrity-')) {
                return new CommandResult(0, '');
            }

            // docker kill — the poll-loop timeout cleanup
            if (str_starts_with($command, 'docker kill ')) {
                return new CommandResult(0, '');
            }

            // docker inspect --format '{{json .}}' for container detection (exact format, not .State)
            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }

            // docker image inspect --format '{{.Id}} {{json .RepoDigests}}'
            if (str_starts_with($command, "docker image inspect --format '{{.Id}} {{json .RepoDigests}}'")) {
                return new CommandResult(0, $config['image_inspect']);
            }

            // restic cat config (probe)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'cat config')) {
                return $config['restic_cat_config'];
            }

            // restic init
            if (str_contains($command, 'restic/restic') && str_contains($command, 'init')) {
                return $config['restic_init'];
            }

            // restic backup launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'backup --json')) {
                return $config['restic_backup_launch'];
            }

            // restic stats launch (for snapshotFootprint)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'stats') && str_contains($command, '--mode raw-data') && str_contains($command, '--json')) {
                return $config['restic_stats_launch'];
            }

            // docker inspect state for probe/init containers (stratum-restic-init-)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-init-')) {
                static $initPoll = 0;
                $initPoll++;
                if ($initPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }
                if ($initPoll === 2) {
                    return new CommandResult(0, $config['docker_inspect_probe_state_stopped']);
                }
                if ($initPoll === 3) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_init_state_stopped']);
            }

            // restic snapshots (snapshotPaths)
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['restic_snapshots_launch'] ?? new CommandResult(0, 'snapshots-container-id');
            }

            // docker inspect state for snapshots container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-snap-')) {
                static $snapPoll = 0;
                $snapPoll++;
                if ($snapPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for snapshots container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, $config['docker_snapshots_logs'] ?? '[]');
            }

            // docker rm -f snapshots container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-snap-')) {
                return $config['snapshots_cleanup'] ?? new CommandResult(0, '');
            }

            // docker inspect state for stats container (polling) - must come before generic restic-
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-stats-')) {
                static $statsPoll = 0;
                $statsPoll++;
                if ($config['stats_poll_never_exits'] ?? false) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }
                if ($statsPoll === 1) {
                    return new CommandResult(0, '{"Running":true,"ExitCode":0}');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs for stats container - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-stats-')) {
                return new CommandResult(0, $config['docker_restic_stats_logs'] ?? '{}');
            }

            // docker rm -f stats container - must come before generic restic-
            if (str_contains($command, 'docker rm -f stratum-restic-stats-')) {
                return $config['restic_cleanup'] ?? new CommandResult(0, '');
            }

            // docker logs for probe/init containers (stratum-restic-init-) - must come before generic restic-
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-init-')) {
                return new CommandResult(0, '');
            }

            // docker inspect state for backup/restic containers (polling)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $resticPoll = 0;
                $resticPoll++;
                if ($config['restic_poll_times_out_once'] ?? false) {
                    // Poll 1: running. Poll 2: the SSH session drops. Poll 3: stopped.
                    if ($resticPoll === 2) {
                        throw new TimeoutException('SSH command timed out: '.$command);
                    }

                    return new CommandResult(0, '{"Running":'.($resticPoll === 1 ? 'true' : 'false').',"ExitCode":0}');
                }

                if ($resticPoll === 1) {
                    return new CommandResult(0, $config['docker_inspect_state_running']);
                }

                return new CommandResult(0, $config['docker_inspect_state_stopped']);
            }

            // docker logs
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['docker_logs']);
            }

            // docker rm -f restic container
            if (str_contains($command, 'docker rm -f stratum-restic-')) {
                return $config['restic_cleanup'];
            }

            // staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir mkdir
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/compose')) {
                return $config['compose_mkdir'];
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            // compose staging dir cleanup
            if ((str_contains($command, 'rm -rf') || str_contains($command, '--entrypoint rm')) && str_contains($command, '/compose')) {
                return new CommandResult(0, '');
            }

            // compose: test -f for compose files and .env (source check)
            if (str_starts_with($command, 'test -f ') && (str_contains($command, '/home/user/') || str_contains($command, '.env')) && ! str_contains($command, '/compose/')) {
                return new CommandResult(0, "OK\n");
            }

            // compose: test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // compose: cat for compose files and .env (source read)
            if (str_starts_with($command, 'cat ') && (str_contains($command, '/home/user/') || str_contains($command, '.env'))) {
                if (str_ends_with($command, ".env'")) {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\n");
                }

                return new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n");
            }

            // compose: base64 write to staging destination
            if (str_contains($command, 'base64 -d >') && str_contains($command, '/compose/')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    if ($expectDisconnectOnce) {
        $executor->shouldReceive('disconnect')
            ->once()
            ->with($server);
    } else {
        $executor->shouldReceive('disconnect')
            ->zeroOrMoreTimes()
            ->with(Mockery::type(Server::class));
    }

    return [$executor];
}

/**
 * Resolve (or provision) the BackupRepository for a (server, destination) pair.
 *
 * Tests historically keyed backups by destination id via the now-removed
 * Backup::booted() shim; this helper provides the real repository id.
 */
function backup_repository_for(Server $server, BackupDestination $destination): BackupRepository
{
    return app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);
}

/**
 * Extract the `data-modal="<name>" … </ui-modal>` segment from rendered HTML.
 *
 * Fails loudly when the segment is absent so a markup change breaks the test
 * instead of silently falling back to the whole document.
 */
function modalSegment(string $html, string $name): string
{
    $pattern = '/data-modal="'.preg_quote($name, '/').'"'.'.*?<\/ui-modal>/s';
    if (preg_match($pattern, $html, $matches) !== 1) {
        throw new RuntimeException("Modal segment not found: {$name}");
    }

    return $matches[0];
}

/**
 * Assert that a rendered HTML document contains a horizontally scrollable
 * table region with the given label and minimum width.
 */
function assertScrollRegion(string $html, string $label, string $minWidth): void
{
    expect($html)->toContain('overflow-x-auto')
        ->and($html)->toContain('role="region"')
        ->and($html)->toContain('aria-label="'.$label.'"')
        ->and($html)->toContain($minWidth)
        ->and($html)->toContain('lg:min-w-full');
}

/**
 * Parse rendered HTML into an XPath handle for DOM-level assertions.
 *
 * The `<?xml encoding="utf-8" ?>` prefix forces libxml to decode the markup as
 * UTF-8; without it, non-ASCII content (names, em dashes) is decoded as
 * ISO-8859-1, so text assertions mangle or miss. Internal errors are silenced
 * because Livewire markup is not strict HTML, and the error buffer is cleared
 * afterwards so a malformed fragment cannot leak warnings into a later parse.
 */
function tableDom(string $html): DOMXPath
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    return new DOMXPath($dom);
}

/**
 * Assert that the opening element carrying `data-test="<dataTest>"`
 * (button or anchor) in $html contains $class.
 */
function assertElementHasClass(string $html, string $dataTest, string $class): void
{
    preg_match('/<[^>]*data-test="'.preg_quote($dataTest, '/').'"[^>]*>/', $html, $matches);

    expect($matches[0] ?? '')->toContain($class);
}

/**
 * Assert that the opening element carrying `data-test="<dataTest>"`
 * (button or anchor) in $html does not contain $class.
 */
function assertElementLacksClass(string $html, string $dataTest, string $class): void
{
    preg_match('/<[^>]*data-test="'.preg_quote($dataTest, '/').'"[^>]*>/', $html, $matches);

    expect($matches[0] ?? '')->not->toContain($class);
}

/**
 * Run a restore test through the shipped (adopt/prepare/verifyNext/finalize)
 * path, mirroring RunVerificationJob. Used by feature tests that previously
 * called the legacy single-application restore path directly.
 */
function runShippedRestoreTest(RestoreTestRunner $runner, VerificationRun $run): void
{
    $lifecycle = app(VerificationRunLifecycle::class);

    if ($run->status === VerificationRunStatus::QUEUED) {
        $adopted = $lifecycle->adopt($run);

        if (! $adopted) {
            return;
        }
    } elseif ($run->status !== VerificationRunStatus::RUNNING) {
        return;
    }

    $run->refresh();

    try {
        $runner->prepare($run);

        $run->refresh();

        if ($run->status !== VerificationRunStatus::RUNNING) {
            return;
        }

        while ($runner->verifyNext($run)) {
            $run->refresh();

            if ($run->status !== VerificationRunStatus::RUNNING) {
                return;
            }
        }

        $run->refresh();

        if ($run->status !== VerificationRunStatus::RUNNING) {
            return;
        }

        $runner->finalize($run);
    } catch (Throwable $e) {
        $lifecycle->handleFailure($run, $e, $run->server, app(AuditLogger::class));
    }
}
