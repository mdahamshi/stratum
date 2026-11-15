<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Deploy\DeploymentPlanner;
use App\Services\Deploy\RetainedDatabaseResetter;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Shared\ComposeInputResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Recording executor that captures all execute calls for verification
 */
class ResetRetainedDatabaseRecordingExecutor implements ServerExecutor
{
    /** @var array<array{server: Server, command: string, timeout: int|null, result: CommandResult}> */
    public array $executed = [];

    /** @var array<CommandResult> */
    public array $responses = [];

    public function __construct(array $responses = [])
    {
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

beforeEach(function (): void {
    $this->user = User::factory()->create();

    $this->source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($this->user);
});

/**
 * Create a restore with a backup that has compose files declaring database volumes
 */
function createRestoreWithDatabaseVolumes(
    User $user,
    Server $source,
    Server $target,
    array $composeFiles,
    array $dbDumps = []
): Restore {
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepositoryProvisioner::class;

    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => [
            'compose_files' => $composeFiles,
            'db_dumps' => $dbDumps,
            'snapshot' => ['snapshot_id' => 'snap123', 'stored_bytes' => 1024],
        ],
    ]);

    // Create applications for each project to match db_dumps
    foreach ($composeFiles as $composeFile) {
        $project = $composeFile['project'] ?? 'unknown';
        Application::factory()->create([
            'server_id' => $source->id,
            'compose_project' => $project,
            'slug' => $project,
            'image' => 'postgres:16',
            'container_name' => $project.'-db-1',
            'compose_working_dir' => $composeFile['working_dir'] ?? '/opt/'.$project,
            'runtime_env' => ['POSTGRES_PASSWORD=secret', "POSTGRES_USER={$project}", "POSTGRES_DB={$project}"],
            'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
        ]);
    }

    return Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);
}

/**
 * Set up compose file responses for a project with a database service using a named volume
 */
function setupComposeResponsesForDatabase(ResetRetainedDatabaseRecordingExecutor $executor, string $volumeName = 'db_data', bool $external = false): void
{
    $volumeConfig = $external
        ? "volumes:\n  db_data:\n    external: true\n    name: {$volumeName}\n"
        : "volumes:\n  db_data:\n    name: {$volumeName}\n";

    $composeYaml = "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\n{$volumeConfig}";

    // Provide responses for multiple cat calls (compose file + .env for each project)
    // We'll provide enough responses for 2 projects (4 cat calls)
    $executor->responses = [
        // Project 1 compose file
        new CommandResult(0, $composeYaml, ''),
        // Project 1 .env (present but empty is fine — exit 0 so buildPlan doesn't throw)
        new CommandResult(0, '', ''),
        // Project 2 compose file
        new CommandResult(0, $composeYaml, ''),
        // Project 2 .env
        new CommandResult(0, '', ''),
    ];
}

/**
 * Build a RetainedDatabaseResetter with the given executor
 */
function buildResetter(ServerExecutor $executor): RetainedDatabaseResetter
{
    return new RetainedDatabaseResetter(
        $executor,
        new DeploymentPlanner(new StackProjectPlanBuilder(new ComposeInputResolver), new ComposeInputResolver),
        new ComposeInputResolver
    );
}

describe('RetainedDatabaseResetter::volumeNames', function (): void {
    it('returns volume names for the failed project only', function (): void {
        $executor = new ResetRetainedDatabaseRecordingExecutor;
        setupComposeResponsesForDatabase($executor, 'web_db_data');

        $restore = createRestoreWithDatabaseVolumes(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
                ['compose_project' => 'api', 'service' => 'db', 'engine' => 'postgres', 'database' => 'api', 'user' => 'api', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/api.sql'],
            ]
        );

        // Add failed deployment for 'web' project only
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);

        $resetter = buildResetter($executor);
        $names = $resetter->volumeNames($restore, ['web']);

        expect($names)->toContain('web_db_data');
        // Should NOT contain api's volume since that project didn't fail
        expect($names)->not->toContain('api_db_data');
    });
});

describe('RetainedDatabaseResetter::resetRetainedDatabase', function (): void {
    beforeEach(function (): void {
        $this->executor = new ResetRetainedDatabaseRecordingExecutor;
        setupComposeResponsesForDatabase($this->executor, 'web_db_data');

        $this->restore = createRestoreWithDatabaseVolumes(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
                ['compose_project' => 'api', 'service' => 'db', 'engine' => 'postgres', 'database' => 'api', 'user' => 'api', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/api.sql'],
            ]
        );

        // Add failed deployment for 'web' project only (the one with 'already contains tables')
        Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);

        // Add a plain failed deployment for 'api' project (should NOT be processed)
        Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'api',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'error' => 'volume mount failed',
            'completed_at' => now(),
        ]);
    });

    it('refuses external:true volume with no docker volume rm executed', function (): void {
        // Override with external volume
        $this->executor = new ResetRetainedDatabaseRecordingExecutor;
        setupComposeResponsesForDatabase($this->executor, 'web_db_data', external: true);

        $resetter = buildResetter($this->executor);
        $result = $resetter->resetRetainedDatabase($this->restore, ['web']);

        expect($result['refused'])->toBeTrue();
        expect($result['removed'])->toBe(0);
        expect($result['message'])->toContain('external');

        // Verify NO docker volume rm was executed
        $rmCalls = collect($this->executor->executed)->filter(fn ($call) => str_starts_with($call['command'], 'docker volume rm'));
        expect($rmCalls)->toBeEmpty();
    });

    it('refuses volume referenced by a container with container name in message, no rm executed', function (): void {
        // docker ps -a returns a container name
        $this->executor->responses = array_merge($this->executor->responses ?? [], [
            // docker ps -a --filter volume=web_db_data
            new CommandResult(0, "container1\ncontainer2\n", ''),
        ]);

        $resetter = buildResetter($this->executor);
        $result = $resetter->resetRetainedDatabase($this->restore, ['web']);

        expect($result['refused'])->toBeTrue();
        expect($result['removed'])->toBe(0);
        expect($result['message'])->toContain('container1');
        expect($result['message'])->toContain('container2');

        // Verify NO docker volume rm was executed
        $rmCalls = collect($this->executor->executed)->filter(fn ($call) => str_starts_with($call['command'], 'docker volume rm'));
        expect($rmCalls)->toBeEmpty();
    });

    it('removes safe volume via docker volume rm with resolved name, ShellQuote-quoted', function (): void {
        // docker ps -a returns empty (no containers using the volume)
        $this->executor->responses = array_merge($this->executor->responses ?? [], [
            // docker ps -a --filter volume=web_db_data
            new CommandResult(0, '', ''),
            // docker volume rm 'web_db_data'
            new CommandResult(0, 'web_db_data', ''),
        ]);

        $resetter = buildResetter($this->executor);
        $result = $resetter->resetRetainedDatabase($this->restore, ['web']);

        expect($result['refused'])->toBeFalse();
        expect($result['removed'])->toBe(1);
        expect($result['volumes'])->toContain('web_db_data');

        // Verify docker volume rm was executed with ShellQuote-quoted name
        $rmCalls = collect($this->executor->executed)->filter(fn ($call) => str_starts_with($call['command'], 'docker volume rm'));
        expect($rmCalls)->toHaveCount(1);
        expect($rmCalls->first()['command'])->toBe("docker volume rm 'web_db_data'");

        // Verify docker ps -a was called with ShellQuote-quoted name
        $psCalls = collect($this->executor->executed)->filter(fn ($call) => str_contains($call['command'], 'docker ps -a --filter volume='));
        expect($psCalls)->toHaveCount(1);
        expect($psCalls->first()['command'])->toBe("docker ps -a --filter volume='web_db_data' --format '{{.Names}}'");
    });

    it('removes the retained volume for the failed project after the guards pass', function (): void {
        // docker ps -a returns empty (no containers using the volume)
        $this->executor->responses = array_merge($this->executor->responses ?? [], [
            // docker ps -a --filter volume=web_db_data
            new CommandResult(0, '', ''),
            // docker volume rm 'web_db_data'
            new CommandResult(0, 'web_db_data', ''),
        ]);

        $resetter = buildResetter($this->executor);
        $result = $resetter->resetRetainedDatabase($this->restore, ['web']);

        expect($result['removed'])->toBe(1);
        expect($result['refused'])->toBeFalse();
        expect($result['volumes'])->toContain('web_db_data');
    });
});

describe('Livewire component: reset retained database modal', function (): void {
    beforeEach(function (): void {
        $this->executor = new ResetRetainedDatabaseRecordingExecutor;

        // Prepend ONE du-probe response so set('targetServerId', ...) consumes it
        // instead of the first compose cat response. Exit 255 (not 1/2) with empty
        // stdout makes probeRestoreTreeSizes throw-and-catch, leaving restoreTreeSizes
        // [] without affecting the card render.
        $duProbeResponse = new CommandResult(255, '', '');
        $composeResponses = [
            // web compose file (top-level volumes: declaration with explicit name)
            new CommandResult(0, "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n", ''),
            // web .env (empty but present — exit 0 so buildPlan doesn't throw)
            new CommandResult(0, '', ''),
        ];
        $this->executor->responses = array_merge([$duProbeResponse], $composeResponses);

        $this->restore = createRestoreWithDatabaseVolumes(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
            ]
        );

        // Add failed deployment with 'already contains tables' error
        Deployment::factory()->create([
            'restore_id' => $this->restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);

        // Bind the recording executor
        [$rootTree, $recording] = recordingRootTree($this->executor);
        app()->instance(ServerExecutor::class, $recording);
    });

    it('renders reset-retained-database trigger only for FAILED deployment with already contains tables error', function (): void {
        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id);

        // Should show the reset button for the failed deployment
        $component->assertSee('data-test="reset-retained-database"', escape: false);
        $component->assertSee('Reset retained database');
    });

    it('does NOT render reset-retained-database trigger for plain FAILED deployment', function (): void {
        // Use a fresh source server whose ONLY restore is a plain failed deploy
        // (the beforeEach dirty restore lives on $this->source and would still
        //  render the trigger, so this test needs its own clean source).
        $plainSource = Server::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Plain Source',
            'connection_status' => ServerConnectionStatus::CONNECTED,
        ]);

        $plainRestore = createRestoreWithDatabaseVolumes(
            $this->user,
            $plainSource,
            $this->target,
            [
                [
                    'project' => 'api',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'api', 'service' => 'db', 'engine' => 'postgres', 'database' => 'api', 'user' => 'api', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/api.sql'],
            ]
        );

        Deployment::factory()->create([
            'restore_id' => $plainRestore->id,
            'project' => 'api',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'error' => 'volume mount failed',
            'completed_at' => now(),
        ]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $plainSource])
            ->set('targetServerId', $this->target->id);

        // Should NOT show the reset button for plain failed deployment
        $component->assertDontSee('data-test="reset-retained-database"', escape: false);
    });

    it('openResetRetainedDatabaseModal fills the volume list in the modal', function (): void {
        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id)
            ->call('openResetRetainedDatabaseModal', $this->restore->id);

        // Verify modal is open
        $component->assertSet('showResetRetainedDatabaseModal', true);
        // Verify volume names are populated
        $component->assertSet('resetVolumeNames', ['web_db_data']);
        // Verify resettingRestoreId is set
        $component->assertSet('resettingRestoreId', $this->restore->id);
    });

    it('openResetRetainedDatabaseModal fills resetVolumeNames with only the failed project volume when multiple projects exist', function (): void {
        $this->executor = new ResetRetainedDatabaseRecordingExecutor;
        $webComposeYaml = "services:\n  db:\n    image: postgres:16\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web_db_data\n";
        $apiComposeYaml = "services:\n  app:\n    image: nginx:alpine\n";
        // Prepend du-probe response (consumed by set('targetServerId')), then
        // compose+env cats per project in manifest order (web, api).
        $this->executor->responses = [
            new CommandResult(255, '', ''),          // du probe (fails, zero rows)
            new CommandResult(0, $webComposeYaml, ''), // web compose
            new CommandResult(0, '', ''),              // web .env
            new CommandResult(0, $apiComposeYaml, ''), // api compose
            new CommandResult(0, '', ''),              // api .env
        ];

        $restore = createRestoreWithDatabaseVolumes(
            $this->user,
            $this->source,
            $this->target,
            [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/.env'],
                    'status' => 'ok',
                ],
            ],
            [
                ['compose_project' => 'web', 'service' => 'db', 'engine' => 'postgres', 'database' => 'web', 'user' => 'web', 'password' => 'secret', 'status' => 'ok', 'dump_path' => '/dumps/web.sql'],
            ]
        );

        // Only 'web' has the dirty-target error; 'api' has no database volume.
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::DUMPS,
            'error' => 'database volume web_db_data already contains tables; deployment is not retryable',
            'completed_at' => now(),
        ]);
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'api',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'error' => 'volume mount failed',
            'completed_at' => now(),
        ]);

        [$rootTree, $recording] = recordingRootTree($this->executor);
        app()->instance(ServerExecutor::class, $recording);

        Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id)
            ->call('openResetRetainedDatabaseModal', $restore->id)
            ->assertSet('showResetRetainedDatabaseModal', true)
            ->assertSet('resetVolumeNames', ['web_db_data']);
    });

    it('clears the not retryable marker and re-dispatches retry when resetRetainedDatabase succeeds', function (): void {
        Queue::fake();

        $failedDeployment = Deployment::query()
            ->where('restore_id', $this->restore->id)
            ->where('project', 'web')
            ->firstOrFail();

        // beforeEach queue after set('targetServerId', ...) consumes du probe: [web compose, web env]
        // resetRetainedDatabase() -> service builds plan (consumes compose, env), runs ps -a and volume rm.
        // retryDeployment() dispatches the job; deploy flow probes use default empty executor responses.
        $this->executor->responses = array_merge($this->executor->responses, [
            new CommandResult(0, '', ''),            // docker ps -a (no containers)
            new CommandResult(0, 'web_db_data', ''), // docker volume rm
        ]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id)
            ->call('resetRetainedDatabase', $this->restore->id);

        $failedDeployment->refresh();
        expect($failedDeployment->error)->toBeNull();

        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'success'
                && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
        });
    });
});
