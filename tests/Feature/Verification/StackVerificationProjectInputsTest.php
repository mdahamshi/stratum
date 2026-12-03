<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Data\Deploy\StackPlanIssue;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\StackPlanIssueKind;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Shared\ComposeInputResolver;
use App\Services\Verification\ManifestComposeScope;
use App\Services\Verification\StackVerificationProjectInputs;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);
});

/**
 * Creates a mock ServerExecutor that simulates a restored fixture tree for StackVerificationProjectInputs.
 *
 * The fixture tree contains:
 * - /restored/opt/stack/docker-compose.yml
 * - /restored/opt/stack/.env
 * - /restored/var/lib/docker/volumes/postgres-data/_data (directory)
 * - /restored/var/lib/docker/volumes/redis-data/_data (directory)
 * - /restored/var/tmp/stratum/dumps/my-stack/db.sql.gz
 *
 * @param  array<string, string>  $fileContents  Map of absolute restored path => file contents
 */
function makeInputsExecutor(Server $server, array &$executed, array $fileContents = []): ServerExecutor
{
    $defaultCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    $defaultFiles = [
        '/restored/opt/stack/docker-compose.yml' => $defaultCompose,
        '/restored/opt/stack/.env' => "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n",
        '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz' => 'dummy dump content',
    ];

    $allFiles = array_merge($defaultFiles, $fileContents);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $allFiles): CommandResult {
            $executed[] = $command;

            // cat commands for reading restored compose files and .env
            // Command format: cat '/path/to/file' 2>/dev/null || true
            if (str_starts_with($command, 'cat ')) {
                // Extract the quoted path from the cat command
                $path = null;
                if (preg_match('/^cat\s+[\'"]([^\'"]+)[\'"]/', $command, $matches)) {
                    $path = $matches[1];
                } else {
                    // Fallback: try to extract path after 'cat '
                    $path = trim(substr($command, 4));
                    $path = trim($path, "'\" \t");
                    // Remove any trailing shell redirections
                    $path = preg_replace('/\s+2>.*$/', '', $path);
                }
                if ($path !== null && isset($allFiles[$path])) {
                    return new CommandResult(0, $allFiles[$path]);
                }

                return new CommandResult(1, '', 'No such file or directory');
            }

            // test -d for directory probe (verification bind classification)
            if (str_starts_with($command, 'test -d ')) {
                // By default, return failure (not a directory) for unknown paths
                // This matches the common case of skipped binds being files like /etc/localtime
                return new CommandResult(1, '', 'Not a directory');
            }

            // docker image inspect for build-only service candidate resolution
            if (str_starts_with($command, 'docker image inspect ')) {
                return new CommandResult(0, '[]');
            }

            // df -Pk for any disk space checks
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Creates a StackVerificationProjectInputs instance with a real StackProjectPlanBuilder.
 */
function makeInputs(ServerExecutor $executor): StackVerificationProjectInputs
{
    return new StackVerificationProjectInputs(
        $executor,
        new StackProjectPlanBuilder(new ComposeInputResolver),
        new ComposeInputResolver,
        new ManifestComposeScope
    );
}

/**
 * Creates the standard fixture stack: server, backup, two applications (db + web), storage items, classifications.
 *
 * @return array{server: Server, backup: Backup, dbApp: Application, webApp: Application}
 */
function createInputsStackFixtures(): array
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
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'my-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => [
                'snapshot_id' => 'abc123',
                'paths' => [
                    '/var/lib/docker/volumes/postgres-data/_data',
                    '/var/lib/docker/volumes/web-cache/_data',
                    '/opt/stack/docker-compose.yml',
                    '/opt/stack/.env',
                    '/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                ],
            ],
        ],
    ]);

    $dbApp = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'postgres:15',
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'POSTGRES_DB=myapp', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    $webApp = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    // Storage items for both services
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $webApp->id,
        'name' => 'web-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/web-cache/_data',
        'docker_volume_name' => 'web-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
    ]);

    return [$server, $backup, $dbApp, $webApp];
}

it('builds composeYaml map from restored compose files', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['composeYaml'])
        ->toBeArray()
        ->toHaveKey('/restored/opt/stack/docker-compose.yml')
        ->and($result['composeYaml']['/restored/opt/stack/docker-compose.yml'])->toContain('postgres:15')
        ->and($result['composeYaml']['/restored/opt/stack/docker-compose.yml'])->toContain('nginx:latest')
        ->and($result['composeYaml'])->toHaveKey('/restored/opt/stack/.env')
        ->and($result['composeYaml']['/restored/opt/stack/.env'])->toContain('POSTGRES_PASSWORD=secret');
});

it('builds bindMap from bind mount storage items', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a bind mount storage item for the db app
    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'config-bind',
        'mount_path' => '/etc/postgresql',
        'host_path' => '/etc/postgresql',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['bindMap'])
        ->toBeArray()
        ->toHaveKey('/etc/postgresql')
        ->and($result['bindMap']['/etc/postgresql'])->toBe('/restored/etc/postgresql');
});

it('builds bindMap for a non-PERSISTENT service in the same compose project', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a bind mount storage item for the web app (non-PERSISTENT in selector context)
    $webBindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $webApp->id,
        'name' => 'web-config-bind',
        'mount_path' => '/etc/nginx',
        'host_path' => '/etc/nginx',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webBindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    // Pass both apps as the subject (simulating the expanded Stack subject)
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['bindMap'])
        ->toBeArray()
        ->toHaveKey('/etc/nginx')
        ->and($result['bindMap']['/etc/nginx'])->toBe('/restored/etc/nginx');
});

it('builds images map from applications', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->toHaveKey('web')
        ->and($result['images']['db'])->toBe('postgres:15')
        ->and($result['images']['web'])->toBe('nginx:latest');
});

it('adds build-only service image when docker image inspect succeeds', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $buildOnlyCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."  migrate:\n"
        ."    build: .\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $buildOnlyCompose,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['images'])->toHaveKey('migrate')
        ->and($result['images']['migrate'])->toBe('my-stack-migrate');
});

it('omits build-only service image when docker image inspect fails', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $buildOnlyCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."  migrate:\n"
        ."    build: .\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    // Canned executor returning failure for docker image inspect
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $buildOnlyCompose): CommandResult {
            $executed[] = $command;
            if (str_starts_with($command, 'cat ')) {
                $path = null;
                if (preg_match('/^cat\\s+[\\\'"]([^\\\'"]+)[\\\'"]/', $command, $matches)) {
                    $path = $matches[1];
                }
                if ($path === '/restored/opt/stack/docker-compose.yml') {
                    return new CommandResult(0, $buildOnlyCompose);
                }
                if ($path === '/restored/opt/stack/.env') {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n");
                }

                return new CommandResult(1, '', 'No such file or directory');
            }
            if (str_starts_with($command, 'docker image inspect ')) {
                return new CommandResult(1, '', 'No such image');
            }
            if (str_starts_with($command, 'test -d ')) {
                return new CommandResult(1, '', 'Not a directory');
            }
            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['images'])->not->toHaveKey('migrate');
});

it('builds volumes with key, source, destination from docker volume storage items', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['volumes'])->toBeArray()->toHaveCount(2);

    $volumesByKey = collect($result['volumes'])->keyBy('key');

    expect($volumesByKey)->toHaveKey('postgres-data')
        ->and($volumesByKey['postgres-data']['source'])->toBe('/restored/var/lib/docker/volumes/postgres-data/_data')
        ->and($volumesByKey['postgres-data']['destination'])->toBe('/restored/verification/volumes/postgres-data');

    expect($volumesByKey)->toHaveKey('web-cache')
        ->and($volumesByKey['web-cache']['source'])->toBe('/restored/var/lib/docker/volumes/web-cache/_data')
        ->and($volumesByKey['web-cache']['destination'])->toBe('/restored/verification/volumes/web-cache');
});

it('finds envPath from manifest', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['envPath'])->toBe('/restored/opt/stack/.env');
});

it('builds databases with service, engine, credentials, dump_source, volume_keys, volume_declarations', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['databases'])->toBeArray()->toHaveCount(1);

    $db = $result['databases'][0];

    expect($db['service'])->toBe('db')
        ->and($db['engine'])->toBe('postgres')
        ->and($db['database'])->toBe('myapp')
        ->and($db['user'])->toBe('postgres')
        ->and($db['password'])->toBe('secret')
        ->and($db['dump_source'])->toBe('/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz')
        ->and($db['dump_mount'])->toBe('/stratum-dumps')
        ->and($db['volume_keys'])->toBe(['postgres-data'])
        ->and($db['volume_declarations'])->toHaveKey('postgres-data')
        ->and($db['volume_declarations']['postgres-data']['external'])->toBeFalse();
});

it('returns projectName and workingDir from applications', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['projectName'])->toBe('my-stack')
        ->and($result['workingDir'])->toBe('/opt/stack');
});

it('throws when a docker volume is external', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Override compose file to declare postgres-data as external
    $externalCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."volumes:\n"
        ."  postgres-data:\n"
        ."    external: true\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $externalCompose,
    ]);

    $inputs = makeInputs($executor);

    expect(fn () => $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack'))
        ->toThrow(InvalidArgumentException::class, 'volume postgres-data is external; verification cannot remap it');
});

it('skips services without database engine', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // web (nginx) has no database engine, so it should not appear in databases
    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['databases'])->toHaveCount(1)
        ->and($result['databases'][0]['service'])->toBe('db');
});

it('handles missing .env gracefully (returns null)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Remove .env from manifest and file system
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/opt/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        // No .env file in the restored tree
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['envPath'])->toBeNull();
});

it('handles multi-document YAML in compose files', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $multiDocCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."---\n"
        ."version: '3.8'\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $multiDocCompose,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['volumes'])->toHaveCount(2);
    $volumesByKey = collect($result['volumes'])->keyBy('key');
    expect($volumesByKey)->toHaveKey('postgres-data');
    expect($volumesByKey)->toHaveKey('web-cache');
});

it('resolves volume key via prefix match (project_key)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Docker volume name follows Compose convention: project_key = "my-stack_postgres-data"
    // Compose declares "postgres-data" key
    $dbApp->storageItems()->update(['docker_volume_name' => 'my-stack_postgres-data']);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    $volumesByKey = collect($result['volumes'])->keyBy('key');
    expect($volumesByKey)->toHaveKey('postgres-data')
        ->and($volumesByKey['postgres-data']['source'])->toBe('/restored/var/lib/docker/volumes/my-stack_postgres-data/_data');
    // web-cache should still resolve via direct match
    expect($volumesByKey)->toHaveKey('web-cache')
        ->and($volumesByKey['web-cache']['source'])->toBe('/restored/var/lib/docker/volumes/web-cache/_data');
});

it('resolves volume key via project-prefixed match (project_key)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Compose project is "my-stack", declared volume key is "open-webui"
    // Docker volume name follows Compose convention: project_key = "my-stack_open-webui"
    // Add a new storage item to webApp for the open-webui volume
    $openWebuiStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $webApp->id,
        'name' => 'open-webui',
        'mount_path' => '/app/data',
        'host_path' => '/var/lib/docker/volumes/my-stack_open-webui/_data',
        'docker_volume_name' => 'my-stack_open-webui',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 256 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $openWebuiStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Update compose to declare "open-webui" volume IN ADDITION to existing volumes
    $composeWithOpenWebui = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."      - open-webui:/app/data\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n"
        ."  open-webui: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $composeWithOpenWebui,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    $volumesByKey = collect($result['volumes'])->keyBy('key');
    expect($volumesByKey)->toHaveKey('open-webui')
        ->and($volumesByKey['open-webui']['source'])->toBe('/restored/var/lib/docker/volumes/my-stack_open-webui/_data')
        ->and($volumesByKey['open-webui']['destination'])->toBe('/restored/verification/volumes/open-webui');
    // web-cache should still resolve via direct match
    expect($volumesByKey)->toHaveKey('web-cache')
        ->and($volumesByKey['web-cache']['source'])->toBe('/restored/var/lib/docker/volumes/web-cache/_data');
    // postgres-data should still resolve via direct match
    expect($volumesByKey)->toHaveKey('postgres-data')
        ->and($volumesByKey['postgres-data']['source'])->toBe('/restored/var/lib/docker/volumes/postgres-data/_data');
});

it('resolves volume key via name match', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Compose declares volume with explicit name
    $nameMatchCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."volumes:\n"
        ."  postgres-data:\n"
        ."    name: custom-volume-name\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $nameMatchCompose,
    ]);

    // Docker volume name matches the explicit name for postgres-data
    $dbApp->storageItems()->update(['docker_volume_name' => 'custom-volume-name']);
    // web-cache uses direct match (docker_volume_name = web-cache)

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    $volumesByKey = collect($result['volumes'])->keyBy('key');
    expect($volumesByKey)->toHaveKey('postgres-data')
        ->and($volumesByKey['postgres-data']['source'])->toBe('/restored/var/lib/docker/volumes/custom-volume-name/_data');
    expect($volumesByKey)->toHaveKey('web-cache')
        ->and($volumesByKey['web-cache']['source'])->toBe('/restored/var/lib/docker/volumes/web-cache/_data');
});

it('resolves volume key via project-prefixed match with random project name (e6qutscmfwqblrleknuox7vm_open-webui)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Use a random-looking compose project name as specified in the task
    $projectName = 'e6qutscmfwqblrleknuox7vm';

    // Update both apps to use this project
    $dbApp->update(['compose_project' => $projectName]);
    $webApp->update(['compose_project' => $projectName]);

    // Keep the manifest compose entry aligned with the subject project
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => $projectName,
                    'working_dir' => '/opt/stack',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);
    // Add a new storage item to webApp for the open-webui volume with project-prefixed name
    $openWebuiStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $webApp->id,
        'name' => 'open-webui',
        'mount_path' => '/app/data',
        'host_path' => "/var/lib/docker/volumes/{$projectName}_open-webui/_data",
        'docker_volume_name' => "{$projectName}_open-webui",
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 256 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $openWebuiStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Update compose to declare "open-webui" volume IN ADDITION to existing volumes
    $composeWithOpenWebui = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."      - open-webui:/app/data\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n"
        ."  open-webui: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $composeWithOpenWebui,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), $projectName, '/opt/stack');

    $volumesByKey = collect($result['volumes'])->keyBy('key');
    // The project-prefixed volume should resolve to the declared key "open-webui"
    expect($volumesByKey)->toHaveKey('open-webui')
        ->and($volumesByKey['open-webui']['source'])->toBe("/restored/var/lib/docker/volumes/{$projectName}_open-webui/_data")
        ->and($volumesByKey['open-webui']['destination'])->toBe('/restored/verification/volumes/open-webui');
    // Existing volumes should still resolve via direct match
    expect($volumesByKey)->toHaveKey('web-cache')
        ->and($volumesByKey['web-cache']['source'])->toBe('/restored/var/lib/docker/volumes/web-cache/_data');
    expect($volumesByKey)->toHaveKey('postgres-data')
        ->and($volumesByKey['postgres-data']['source'])->toBe('/restored/var/lib/docker/volumes/postgres-data/_data');
});

it('delegates project building to shared StackProjectPlanBuilder', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Create a spy on the shared builder to verify delegation
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturnUsing(function ($targetPath, $projectName, $workingDir, $slug, $deployPath, $composeDir, $composeYaml, $projectComposePaths, $envPath, $applications, $storageItems, $manifestDbDumps, $dumpProjectKey, $includeDatabaseVolumes) {
            // Verify key parameters passed to shared builder
            expect($projectName)->toBe('my-stack');
            expect($workingDir)->toBe('/opt/stack');
            expect($slug)->toBe('verify-1');
            expect($deployPath)->toBe('/restored/verification');
            expect($composeDir)->toBe('/restored/verification/compose');
            expect($includeDatabaseVolumes)->toBeTrue(); // verification needs DB volumes
            expect($applications)->toHaveCount(2);

            // Verify applications passed to builder are clones with labels enrichment
            expect($applications[0]->metadata)->toHaveKey('labels');
            expect($applications[0]->metadata['labels'])->toHaveKey('com.docker.compose.service');
            expect($applications[0]->metadata['labels']['com.docker.compose.service'])->toBe('db');
            expect($applications[1]->metadata)->toHaveKey('labels');
            expect($applications[1]->metadata['labels'])->toHaveKey('com.docker.compose.service');
            expect($applications[1]->metadata['labels']['com.docker.compose.service'])->toBe('web');
            // com.docker.compose.container-name must not be written
            expect($applications[0]->metadata['labels'])->not->toHaveKey('com.docker.compose.container-name');
            expect($applications[1]->metadata['labels'])->not->toHaveKey('com.docker.compose.container-name');

            // Return minimal valid plan structure
            return [
                'project' => $projectName,
                'working_dir' => $workingDir,
                'slug' => $slug,
                'deploy_path' => $deployPath,
                'compose_dir' => $composeDir,
                'files' => [],
                'env' => null,
                'services' => [
                    ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                    ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
                ],
                'binds' => [],
                'volumes' => [
                    ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                    ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
                ],
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'postgres',
                        'database' => 'myapp',
                        'user' => 'postgres',
                        'password' => 'secret',
                        'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                        'dump_mount' => '/stratum-dumps',
                        'volume_keys' => ['postgres-data'],
                        'volume_declarations' => ['postgres-data' => ['external' => false]],
                    ],
                ],
                'error' => null,
                'issues' => [],
            ];
        });

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);
    $subjectApps = collect([$dbApp, $webApp]);
    // Capture original metadata to verify no mutation of injected labels
    $originalDbAppMetadata = $subjectApps[0]->metadata ?? [];
    $originalWebAppMetadata = $subjectApps[1]->metadata ?? [];

    $result = $inputs->build($server, $backup, '/restored', 1, $subjectApps, 'my-stack', '/opt/stack');

    // Verify the returned shapes match what the runner expects
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['images'])->toHaveKeys(['db', 'web']);
    expect($result['volumes'])->toHaveCount(2);
    expect($result['databases'])->toHaveCount(1);
    expect($result['databases'][0]['service'])->toBe('db');

    // Verify caller applications are NOT mutated - they keep original metadata without injected labels
    // The factory sets labels.backup = 'daily' by default; we only ensure injected labels are not present
    expect($subjectApps[0]->metadata['labels'])->not->toHaveKey('com.docker.compose.service');
    expect($subjectApps[0]->metadata['labels'])->not->toHaveKey('com.docker.compose.container-name');
    expect($subjectApps[1]->metadata['labels'])->not->toHaveKey('com.docker.compose.service');
    expect($subjectApps[1]->metadata['labels'])->not->toHaveKey('com.docker.compose.container-name');
    // Original labels (like backup=daily) should be preserved
    expect($subjectApps[0]->metadata['labels']['backup'])->toBe('daily');
    expect($subjectApps[1]->metadata['labels']['backup'])->toBe('daily');
});

it('tolerates UndeclaredVolume issue by kind and logs warning', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with an UndeclaredVolume issue but no error (divergent)
    // Message deliberately omits "undeclared" to prove kind-based classification works
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => null, // No error, but issues has UndeclaredVolume
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::UndeclaredVolume,
                    message: 'volume xyz is not declared in compose files of project my-stack',
                    project: 'my-stack',
                    volumeName: 'xyz',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    Log::spy();

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should not throw, should return valid result
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['volumes'])->toHaveCount(2);
    // Should log a warning about the orphaned volume
    Log::shouldHaveReceived('warning')->with('verification orphaned volume skipped', Mockery::on(function ($context) {
        return isset($context['project']) && $context['project'] === 'my-stack'
            && isset($context['volume']) && $context['volume'] === 'xyz';
    }));
});

it('classifies ExternalVolume issue by kind and throws with reworded verification message', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with an ExternalVolume issue but no error (divergent)
    // Message deliberately omits "external" to prove kind-based classification works
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => null, // No error, but issues has ExternalVolume
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::ExternalVolume,
                    message: 'volume postgres-data cannot be remapped; deploy cannot remap it',
                    project: 'my-stack',
                    volumeName: 'postgres-data',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    expect(fn () => $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack'))
        ->toThrow(InvalidArgumentException::class, 'volume postgres-data cannot be remapped; verification cannot remap it');
});

it('tolerates MissingDump issue by kind even when prose does not match', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with a MissingDump issue - should be tolerated (no throw)
    // Also demonstrates divergence: error is set but issues has MissingDump
    // Message deliberately omits "dump" to prove kind-based classification works
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some error message', // Error diverges from issues
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::MissingDump,
                    message: 'no completed database backup for service db in project my-stack', // Prose differs from typical
                    project: 'my-stack',
                    service: 'db',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should not throw, should return valid result
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['databases'])->toHaveCount(1);
});

it('tolerates CredentialDerivation issue by kind even when prose does not match', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with a CredentialDerivation issue - should be tolerated (no throw)
    // Also demonstrates divergence: error is set but issues has CredentialDerivation
    // Message deliberately omits "credential" to prove kind-based classification works
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'credential error', // Error diverges from issues
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::CredentialDerivation,
                    message: 'cannot derive database auth for service db in project my-stack', // Prose differs from typical
                    project: 'my-stack',
                    service: 'db',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should not throw, should return valid result
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['databases'])->toHaveCount(1);
});

it('logs verification database inputs dropped warning when databases empty and error present', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with error but empty databases - should log warning
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [], // Empty databases
            'error' => 'database construction failed', // Error present
            'issues' => [], // No issues (or issues that don't throw)
        ]);

    Log::spy();
    Log::shouldReceive('warning')
        ->once()
        ->with('verification database inputs dropped', ['error' => 'database construction failed']);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['databases'])->toBe([]);
});

it('does NOT log verification database inputs dropped when databases are present', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan with error but databases present - should NOT log warning
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [ // Databases present
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some error', // Error present
            'issues' => [],
        ]);

    Log::spy();
    Log::shouldReceive('warning')->never()->with('verification database inputs dropped', Mockery::any());

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['databases'])->toHaveCount(1);
});

it('uses issues for classification, tolerating UndeclaredVolume when they diverge', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan where error says one thing but issues has UndeclaredVolume
    // Classification should follow issues - UndeclaredVolume is now tolerated
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some unrelated error message', // Error diverges
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::UndeclaredVolume,
                    message: 'volume xyz is not declared in compose files of project my-stack',
                    project: 'my-stack',
                    volumeName: 'xyz',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    Log::spy();

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should NOT throw for UndeclaredVolume, should return valid result
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['volumes'])->toHaveCount(2);
    // Should log a warning about the orphaned volume
    Log::shouldHaveReceived('warning')->with('verification orphaned volume skipped', Mockery::on(function ($context) {
        return isset($context['project']) && $context['project'] === 'my-stack'
            && isset($context['volume']) && $context['volume'] === 'xyz';
    }));
});

it('uses issues for classification, ignoring error for ExternalVolume when they diverge', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan where error says one thing but issues has ExternalVolume
    // Classification should follow issues, not error
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some unrelated error message', // Error diverges
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::ExternalVolume,
                    message: 'volume postgres-data cannot be remapped; deploy cannot remap it',
                    project: 'my-stack',
                    volumeName: 'postgres-data',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    // Should throw based on issues (ExternalVolume), not based on error
    expect(fn () => $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack'))
        ->toThrow(InvalidArgumentException::class, 'volume postgres-data cannot be remapped; verification cannot remap it');
});

it('uses issues for classification, tolerating MissingDump when error diverges', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan where error is set but issues has MissingDump
    // Classification should follow issues (MissingDump is tolerated), not error
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some error that would cause throw if followed', // Error diverges
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::MissingDump,
                    message: 'no completed database backup for service db in project my-stack',
                    project: 'my-stack',
                    service: 'db',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    // Should NOT throw because MissingDump is tolerated (follows issues, not error)
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['databases'])->toHaveCount(1);
});

it('uses issues for classification, tolerating CredentialDerivation when error diverges', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    // Spy returns a plan where error is set but issues has CredentialDerivation
    // Classification should follow issues (CredentialDerivation is tolerated), not error
    $sharedBuilder = Mockery::spy(StackProjectPlanBuilder::class);
    $sharedBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'project' => 'my-stack',
            'working_dir' => '/opt/stack',
            'slug' => 'verify-1',
            'deploy_path' => '/restored/verification',
            'compose_dir' => '/restored/verification/compose',
            'files' => [],
            'env' => null,
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'binds' => [],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/var/lib/docker/volumes/postgres-data/_data', 'destination' => '/restored/verification/volumes/postgres-data'],
                ['key' => 'web-cache', 'source' => '/restored/var/lib/docker/volumes/web-cache/_data', 'destination' => '/restored/verification/volumes/web-cache'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'myapp',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/var/tmp/stratum/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'error' => 'some error that would cause throw if followed', // Error diverges
            'issues' => [
                new StackPlanIssue(
                    kind: StackPlanIssueKind::CredentialDerivation,
                    message: 'cannot derive database auth for service db in project my-stack',
                    project: 'my-stack',
                    service: 'db',
                ),
            ],
        ]);

    $inputs = new StackVerificationProjectInputs($executor, $sharedBuilder, new ComposeInputResolver, new ManifestComposeScope);

    // Should NOT throw because CredentialDerivation is tolerated (follows issues, not error)
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    expect($result['databases'])->toHaveCount(1);
});

it('uses ShellQuote for cat command when reading restored compose files', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Use a restored path with spaces to verify quoting
    $restoredRoot = '/restored/with spaces/stack';

    $composeWithSpaces = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:15\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:latest\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        $restoredRoot.'/opt/stack/docker-compose.yml' => $composeWithSpaces,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, $restoredRoot, 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Verify the cat command was called with quoted path
    $catCommands = array_filter($executed, fn ($cmd) => str_starts_with($cmd, 'cat '));
    expect($catCommands)->not->toBeEmpty();

    foreach ($catCommands as $cmd) {
        // Should contain single-quoted path
        expect($cmd)->toMatch('/^cat\s+\'.*\'/');
    }

    expect($result['composeYaml'])->toHaveKey($restoredRoot.'/opt/stack/docker-compose.yml');
});

it('skips orphaned volume in verification and records issue', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Compose declares postgres-data but storage item uses undeclared-volume (orphaned)
    $dbApp->storageItems()->update(['docker_volume_name' => 'undeclared-volume']);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);

    Log::spy();

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should NOT throw for orphaned volume, should return valid result with only declared volumes
    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases', 'projectName', 'workingDir']);
    // Only web-cache volume should be in the plan (postgres-data was orphaned)
    expect($result['volumes'])->toHaveCount(1);
    expect($result['volumes'][0]['key'])->toBe('web-cache');
    // Should log a warning about the orphaned volume
    Log::shouldHaveReceived('warning')->with('verification orphaned volume skipped', Mockery::on(function ($context) {
        return isset($context['project']) && $context['project'] === 'my-stack'
            && isset($context['volume']) && $context['volume'] === 'undeclared-volume';
    }));
});

it('returns skippedVolumes carrying the orphaned volume for verification', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Compose declares postgres-data but storage item uses undeclared-volume (orphaned)
    $dbApp->storageItems()->update(['docker_volume_name' => 'undeclared-volume']);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);

    Log::spy();

    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['skippedVolumes'] ?? null)->toBe([
        [
            'project' => 'my-stack',
            'volume' => 'undeclared-volume',
            'message' => 'volume undeclared-volume is not declared in the compose files of project my-stack',
        ],
    ]);
});

it('builds database entry even when dump is missing (requireDatabaseDumps=false)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Remove db_dumps from manifest - simulating missing dump
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'db_dumps' => [],
        ]),
    ]);

    Log::spy();
    Log::shouldReceive('warning')->never()->with('verification database inputs dropped', Mockery::any());

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Database entry should still exist with empty dump_source
    expect($result['databases'])->toHaveCount(1);
    $db = $result['databases'][0];
    expect($db['service'])->toBe('db')
        ->and($db['engine'])->toBe('postgres')
        ->and($db['database'])->toBe('myapp')
        ->and($db['user'])->toBe('postgres')
        ->and($db['password'])->toBe('secret')
        ->and($db['dump_source'])->toBe('')
        ->and($db['dump_mount'])->toBe('/stratum-dumps')
        ->and($db['volume_keys'])->toBe(['postgres-data'])
        ->and($db['volume_declarations'])->toHaveKey('postgres-data');
});

it('scopes compose reads to the subject project when a foreign project is present', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $foreignCompose = "version: '3.8'\n"
        ."services:\n"
        ."  postgresql:\n"
        ."    image: postgres:16\n"
        ."    volumes:\n"
        ."      - pgdata:/var/lib/postgresql/data\n"
        ."volumes:\n"
        ."  pgdata: null\n";

    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'open-webui',
                    'working_dir' => '/opt/open-webui',
                    'files' => ['/opt/open-webui/docker-compose.yml', '/opt/open-webui/.env'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/open-webui/docker-compose.yml' => $foreignCompose,
        '/restored/opt/open-webui/.env' => "FOREIGN=1\n",
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['composeYaml'])->toHaveKey('/restored/opt/stack/docker-compose.yml')
        ->and($result['composeYaml'])->not->toHaveKey('/restored/opt/open-webui/docker-compose.yml')
        ->and($result['composeYaml'])->not->toHaveKey('/restored/opt/open-webui/.env');

    expect($result['images'])->not->toHaveKey('postgresql')
        ->and($result['images'])->toHaveKey('db')
        ->and($result['images'])->toHaveKey('web');
    expect($result['volumes'])->toHaveCount(2);

    expect($result['envPath'])->toBe('/restored/opt/stack/.env');

    foreach ($executed as $command) {
        expect($command)->not->toContain('open-webui');
    }
});

it('throws when no manifest compose entry matches the subject project', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'open-webui',
                    'working_dir' => '/opt/open-webui',
                    'files' => ['/opt/open-webui/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);

    $thrown = null;
    try {
        $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toContain('my-stack')
        ->and($thrown->getMessage())->toContain('/opt/stack');
});

it('logs a warning when database inputs are dropped due to credential failure', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Clear the DB application's runtime_env so deriveCredentials() returns null
    $dbApp->update(['runtime_env' => []]);

    Log::spy();
    Log::shouldReceive('warning')->once()->with('verification database inputs dropped', Mockery::on(function ($context): bool {
        return is_array($context) && array_key_exists('error', $context);
    }));

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result)->toHaveKeys(['composeYaml', 'bindMap', 'images', 'volumes', 'envPath', 'databases']);
    expect($result['databases'])->toBe([]);
});

it('selects the subject project entry when a foreign project with a non-empty working dir precedes it', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $dbApp->update(['compose_working_dir' => null]);
    $webApp->update(['compose_working_dir' => null]);

    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'open-webui',
                    'working_dir' => '/opt/open-webui',
                    'files' => ['/opt/open-webui/docker-compose.yml', '/opt/open-webui/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'my-stack',
                    'working_dir' => '',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $foreignCompose = "version: '3.8'\n"
        ."services:\n"
        ."  postgresql:\n"
        ."    image: postgres:16\n"
        ."volumes:\n"
        ."  pgdata: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/open-webui/docker-compose.yml' => $foreignCompose,
        '/restored/opt/open-webui/.env' => "FOREIGN=1\n",
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '');

    expect($result['workingDir'])->toBe('')
        ->and($result['composeYaml'])->toHaveKey('/restored/opt/stack/docker-compose.yml')
        ->and($result['composeYaml'])->not->toHaveKey('/restored/opt/open-webui/docker-compose.yml')
        ->and($result['images'])->toHaveKey('db')
        ->and($result['images'])->not->toHaveKey('postgresql');
});

it('matches manifest null or empty working dirs when subject apps have null or empty working dirs', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $dbApp->update(['compose_working_dir' => null]);
    $webApp->update(['compose_working_dir' => '']);

    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => null,
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '');

    expect($result['workingDir'])->toBe('')
        ->and($result['composeYaml'])->toHaveKey('/restored/opt/stack/docker-compose.yml');
});

it('marks restored true when the volume host_path is in snapshot paths and false otherwise', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/var/lib/docker/volumes/postgres-data/_data',
    ]);

    $volumesByKey = collect($result['volumes'])->keyBy('key');

    expect($volumesByKey['postgres-data']['restored'])->toBeTrue()
        ->and($volumesByKey['web-cache']['restored'])->toBeFalse();
});

it('drops an unrestored bind mount: absent from bindMap, listed in droppedBinds, and logged', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // /etc/localtime is a bind mount no snapshot root covers.
    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'localtime-bind',
        'mount_path' => '/etc/localtime',
        'host_path' => '/etc/localtime',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    Log::spy();
    $capturedContext = null;
    Log::shouldReceive('warning')
        ->with('verification bind inputs dropped', Mockery::on(function ($context) use (&$capturedContext): bool {
            $capturedContext = $context;

            return true;
        }));

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/var/lib/docker/volumes/postgres-data/_data',
    ]);

    expect($capturedContext)->toBe(['host_paths' => ['/etc/localtime']])
        ->and($result['bindMap'])->not->toHaveKey('/etc/localtime')
        ->and($result['droppedBinds'])->toBe(['/etc/localtime']);
});

it('keeps a bind whose host_path is under a snapshot root in bindMap', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'nginx-conf-bind',
        'mount_path' => '/etc/nginx/conf.d',
        'host_path' => '/etc/nginx/conf.d',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    Log::spy();
    Log::shouldReceive('warning')->never()->with('verification bind inputs dropped', Mockery::any());

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/etc',
    ]);

    expect($result['bindMap'])
        ->toHaveKey('/etc/nginx/conf.d')
        ->and($result['bindMap']['/etc/nginx/conf.d'])->toBe('/restored/etc/nginx/conf.d')
        ->and($result['droppedBinds'])->toBe([]);
});

it('keeps the legacy bindMap when snapshotPaths is null', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'localtime-bind',
        'mount_path' => '/etc/localtime',
        'host_path' => '/etc/localtime',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    Log::spy();
    Log::shouldReceive('warning')->never()->with('verification bind inputs dropped', Mockery::any());

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['bindMap'])
        ->toHaveKey('/etc/localtime')
        ->and($result['bindMap']['/etc/localtime'])->toBe('/restored/etc/localtime')
        ->and($result['droppedBinds'])->toBe([]);
});

it('passes the passed project name and working dir through unchanged', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Applications keep 'my-stack', but the caller passes a different project,
    // which the inputs service must use as-is (it no longer resolves locally).
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'passed-project',
                    'working_dir' => '/passed/dir',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'passed-project', '/passed/dir');

    expect($result['projectName'])->toBe('passed-project')
        ->and($result['workingDir'])->toBe('/passed/dir');
});

/**
 * Tests for emptyBindMounts classification of skipped binds.
 */
it('classifies a skipped directory bind into emptyBindMounts with stable key, not in bindMap', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a bind mount whose host_path is NOT under any snapshot root
    // and is a directory (test -d succeeds)
    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'config-dir-bind',
        'mount_path' => '/etc/myapp',
        'host_path' => '/etc/myapp',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Mock executor that returns success for 'test -d /etc/myapp'
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // cat commands for reading restored compose files and .env
            if (str_starts_with($command, 'cat ')) {
                if (str_contains($command, 'docker-compose.yml')) {
                    return new CommandResult(0, "version: '3.8'\nservices:\n  db:\n    image: postgres:15\n    volumes:\n      - postgres-data:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\n    volumes:\n      - web-cache:/var/cache/nginx\nvolumes:\n  postgres-data: null\n  web-cache: null\n");
                }
                if (str_contains($command, '.env')) {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n");
                }

                return new CommandResult(1, '', 'No such file or directory');
            }

            // test -d for directory probe
            if (str_starts_with($command, 'test -d ')) {
                // Probe for /etc/myapp - succeeds (it's a directory)
                if (str_contains($command, '/etc/myapp')) {
                    return new CommandResult(0, '');
                }

                return new CommandResult(1, '', 'Not a directory');
            }

            // df -Pk for any disk space checks
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    $inputs = new StackVerificationProjectInputs($executor, new StackProjectPlanBuilder(new ComposeInputResolver), new ComposeInputResolver, new ManifestComposeScope);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/var/lib/docker/volumes/postgres-data/_data',
    ]);

    // The skipped directory bind should be in emptyBindMounts with a stable key
    // and NOT in bindMap (bindMap is restored binds only).
    $expectedKey = 'bind_'.substr(sha1('/etc/myapp'), 0, 10);
    expect($result['emptyBindMounts'])->toBeArray()
        ->toHaveKey('/etc/myapp')
        ->and($result['emptyBindMounts']['/etc/myapp'])->toBe($expectedKey)
        ->and($result['bindMap'])->not->toHaveKey('/etc/myapp')
        ->and($result['droppedBinds'])->not->toContain('/etc/myapp');
});

it('classifies a skipped non-directory bind (file) into droppedBinds, not in emptyBindMounts', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a bind mount whose host_path is a file (test -d fails)
    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'localtime-bind',
        'mount_path' => '/etc/localtime',
        'host_path' => '/etc/localtime',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Mock executor that returns failure for 'test -d /etc/localtime'
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // cat commands for reading restored compose files and .env
            if (str_starts_with($command, 'cat ')) {
                if (str_contains($command, 'docker-compose.yml')) {
                    return new CommandResult(0, "version: '3.8'\nservices:\n  db:\n    image: postgres:15\n    volumes:\n      - postgres-data:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\n    volumes:\n      - web-cache:/var/cache/nginx\nvolumes:\n  postgres-data: null\n  web-cache: null\n");
                }
                if (str_contains($command, '.env')) {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n");
                }

                return new CommandResult(1, '', 'No such file or directory');
            }

            // test -d for directory probe
            if (str_starts_with($command, 'test -d ')) {
                // Probe for /etc/localtime - fails (it's a file)
                if (str_contains($command, '/etc/localtime')) {
                    return new CommandResult(1, '', 'Not a directory');
                }

                return new CommandResult(1, '', 'Not a directory');
            }

            // df -Pk for any disk space checks
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    $inputs = new StackVerificationProjectInputs($executor, new StackProjectPlanBuilder(new ComposeInputResolver), new ComposeInputResolver, new ManifestComposeScope);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/var/lib/docker/volumes/postgres-data/_data',
    ]);

    // The skipped file bind should be in droppedBinds, NOT in emptyBindMounts
    expect($result['droppedBinds'])->toBe(['/etc/localtime'])
        ->and($result['emptyBindMounts'])->toBe([])
        ->and($result['bindMap'])->not->toHaveKey('/etc/localtime');
});

it('keeps a restored bind in bindMap (not in emptyBindMounts or droppedBinds)', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a bind mount whose host_path IS under a snapshot root
    $bindStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $dbApp->id,
        'name' => 'nginx-conf-bind',
        'mount_path' => '/etc/nginx/conf.d',
        'host_path' => '/etc/nginx/conf.d',
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $bindStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Mock executor - no test -d should be called since it's under snapshot root
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            // cat commands for reading restored compose files and .env
            if (str_starts_with($command, 'cat ')) {
                if (str_contains($command, 'docker-compose.yml')) {
                    return new CommandResult(0, "version: '3.8'\nservices:\n  db:\n    image: postgres:15\n    volumes:\n      - postgres-data:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\n    volumes:\n      - web-cache:/var/cache/nginx\nvolumes:\n  postgres-data: null\n  web-cache: null\n");
                }
                if (str_contains($command, '.env')) {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n");
                }

                return new CommandResult(1, '', 'No such file or directory');
            }

            // df -Pk for any disk space checks
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            // Should NOT call test -d for restored binds
            if (str_starts_with($command, 'test -d ')) {
                throw new RuntimeException("Unexpected test -d command for restored bind: {$command}");
            }

            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    $inputs = new StackVerificationProjectInputs($executor, new StackProjectPlanBuilder(new ComposeInputResolver), new ComposeInputResolver, new ManifestComposeScope);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack', [
        '/etc',
    ]);

    // The restored bind should be in bindMap, NOT in emptyBindMounts or droppedBinds
    expect($result['bindMap'])->toHaveKey('/etc/nginx/conf.d')
        ->and($result['bindMap']['/etc/nginx/conf.d'])->toBe('/restored/etc/nginx/conf.d')
        ->and($result['emptyBindMounts'])->toBe([])
        ->and($result['droppedBinds'])->toBe([]);
});

it('skips a missing compose file (ENOENT) without throwing', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Add a second compose file to manifest that doesn't exist in restored tree
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/opt/stack/docker-compose.yml', '/opt/stack/.env', '/opt/stack/missing.yml'],
                    'status' => 'ok',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // The missing file should be skipped, not throw
    expect($result['composeYaml'])->toHaveKey('/restored/opt/stack/docker-compose.yml')
        ->and($result['composeYaml'])->toHaveKey('/restored/opt/stack/.env')
        ->and($result['composeYaml'])->not->toHaveKey('/restored/opt/stack/missing.yml');
});

it('throws RuntimeException on permission denied when reading a compose file', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Create a custom executor that returns permission denied for the compose file
    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if (str_starts_with($command, 'cat ')) {
                // Extract path
                $path = null;
                if (preg_match('/^cat\s+[\'"]([^\'"]+)[\'"]/', $command, $matches)) {
                    $path = $matches[1];
                }
                if ($path !== null && str_contains($path, 'docker-compose.yml')) {
                    return new CommandResult(1, '', 'Permission denied');
                }
                if ($path !== null && str_contains($path, '.env')) {
                    return new CommandResult(0, "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n");
                }

                // Return default compose for other files
                return new CommandResult(0, "version: '3.8'\nservices:\n  db:\n    image: postgres:15\n    volumes:\n      - postgres-data:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\n    volumes:\n      - web-cache:/var/cache/nginx\nvolumes:\n  postgres-data: null\n  web-cache: null\n");
            }
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }
            throw new RuntimeException("Unexpected command in Inputs test: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with(Mockery::type(Server::class));

    $inputs = makeInputs($executor);

    expect(fn () => $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack'))
        ->toThrow(RuntimeException::class, 'cannot read restored compose file /restored/opt/stack/docker-compose.yml: Permission denied');
});

it('successful read of compose file populates the compose map', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    $customCompose = "version: '3.8'\n"
        ."services:\n"
        ."  db:\n"
        ."    image: postgres:16\n"
        ."    volumes:\n"
        ."      - postgres-data:/var/lib/postgresql/data\n"
        ."  web:\n"
        ."    image: nginx:alpine\n"
        ."    volumes:\n"
        ."      - web-cache:/var/cache/nginx\n"
        ."volumes:\n"
        ."  postgres-data: null\n"
        ."  web-cache: null\n";

    $executed = [];
    $executor = makeInputsExecutor($server, $executed, [
        '/restored/opt/stack/docker-compose.yml' => $customCompose,
    ]);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    expect($result['composeYaml'])->toHaveKey('/restored/opt/stack/docker-compose.yml')
        ->and($result['composeYaml']['/restored/opt/stack/docker-compose.yml'])->toContain('postgres:16')
        ->and($result['composeYaml']['/restored/opt/stack/docker-compose.yml'])->toContain('nginx:alpine');
});

it('prefers application image_digest over plan image reference', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Set image_digest on the db app
    $dbApp->update(['image_digest' => 'postgres@sha256:abcdef1234567890abcdef1234567890abcdef12']);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // db should use the digest, web should use the plan image
    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->toHaveKey('web')
        ->and($result['images']['db'])->toBe('postgres@sha256:abcdef1234567890abcdef1234567890abcdef12')
        ->and($result['images']['web'])->toBe('nginx:latest');
});

it('falls back to plan image when application has no image_digest', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // dbApp has no image_digest (null by default)
    // webApp has no image_digest either

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Both should use the plan images
    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->toHaveKey('web')
        ->and($result['images']['db'])->toBe('postgres:15')
        ->and($result['images']['web'])->toBe('nginx:latest');
});

/**
 * Tests for backup manifest image reference resolution in transformImages().
 */
it('uses backup manifest digest when present, winning over application image_digest and plan image', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Set a different image_digest on the application (should be overridden by manifest)
    $dbApp->update(['image_digest' => 'postgres@sha256:app-digest-different-from-manifest']);

    // Add manifest images entry with a digest for the db service
    $backup->update([
        'manifest' => array_merge($backup->manifest, [
            'images' => [
                [
                    'application_id' => $dbApp->id,
                    'container_name' => 'db',
                    'compose_project' => 'my-stack',
                    'compose_working_dir' => '/opt/stack',
                    'compose_service' => 'db',
                    'image' => 'postgres:15',
                    'image_digest' => 'postgres@sha256:manifest-digest-wins',
                ],
            ],
        ]),
    ]);

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // The manifest digest should win over both the application's image_digest and the plan image
    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->and($result['images']['db'])->toBe('postgres@sha256:manifest-digest-wins')
        // web should still use plan image (no manifest entry for web)
        ->and($result['images']['web'])->toBe('nginx:latest');
});

it('falls back to application image_digest when no manifest entry exists', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // Set image_digest on the db app
    $dbApp->update(['image_digest' => 'postgres@sha256:app-digest-fallback']);

    // No manifest images entry for db

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should fall back to application's image_digest
    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->and($result['images']['db'])->toBe('postgres@sha256:app-digest-fallback')
        // web should still use plan image (no image_digest, no manifest entry)
        ->and($result['images']['web'])->toBe('nginx:latest');
});

it('falls back to plan image when no manifest entry and no application image_digest', function (): void {
    [$server, $backup, $dbApp, $webApp] = createInputsStackFixtures();

    // dbApp has no image_digest (null by default)
    // No manifest images entry

    $executed = [];
    $executor = makeInputsExecutor($server, $executed);

    $inputs = makeInputs($executor);
    $result = $inputs->build($server, $backup, '/restored', 1, collect([$dbApp, $webApp]), 'my-stack', '/opt/stack');

    // Should fall back to plan image
    expect($result['images'])
        ->toBeArray()
        ->toHaveKey('db')
        ->and($result['images']['db'])->toBe('postgres:15')
        ->and($result['images']['web'])->toBe('nginx:latest');
});
