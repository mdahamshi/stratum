<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestSubjectKind;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Shared\ComposeInputResolver;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\StackVerificationProjectBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

/**
 * In-memory executor: `cat` reads from the virtual file map, base64 writes and
 * `cp -p` update it. Non-root-tree commands are recorded in `$commands`; the
 * RootTree boundary-prep container commands (recognized by the runRootContainer
 * shape) are recorded separately in `$rootTreeCommands`, so tests can assert
 * that staging writes files and runs only the sanctioned boundary-prep
 * container and never starts workload containers.
 */
final class StackVerificationFakeExecutor implements ServerExecutor
{
    /** @var array<string, string> */
    public array $files = [];

    /** @var list<string> */
    public array $commands = [];

    /** @var list<string> */
    public array $rootTreeCommands = [];

    /**
     * @param  array<string, string>  $files
     */
    public function __construct(array $files = [])
    {
        $this->files = $files;
    }

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $isRootTreeDocker = str_contains($command, 'docker run --rm')
            && (str_contains($command, '--entrypoint sh') || str_contains($command, '--entrypoint rm'));

        if ($isRootTreeDocker) {
            $this->rootTreeCommands[] = $command;

            return new CommandResult(0);
        }

        $this->commands[] = $command;

        if ($command === 'id -u') {
            return new CommandResult(0, "1000\n", '');
        }

        if ($command === 'id -g') {
            return new CommandResult(0, "1000\n", '');
        }

        if (preg_match("/^cat '([^']*)'$/", $command, $matches) === 1) {
            $path = $matches[1];

            return array_key_exists($path, $this->files)
                ? new CommandResult(0, $this->files[$path])
                : new CommandResult(1, '', "cat: {$path}: No such file or directory");
        }

        if (preg_match("/^printf %s '([^']*)' \\| base64 -d > '([^']*)'$/", $command, $matches) === 1) {
            $this->files[$matches[2]] = (string) base64_decode($matches[1], true);

            return new CommandResult(0);
        }

        if (preg_match("/^cp -p '([^']*)' '([^']*)'$/", $command, $matches) === 1) {
            if (! array_key_exists($matches[1], $this->files)) {
                return new CommandResult(1, '', "cp: {$matches[1]}: No such file or directory");
            }

            $this->files[$matches[2]] = $this->files[$matches[1]];

            return new CommandResult(0);
        }

        // Plain mkdir -p (possibly multiple quoted path args).
        if ($this->isPlainMkdir($command)) {
            return new CommandResult(0);
        }

        // Conditional-move family: existence-conditional staging move.
        if ($this->isConditionalStagingMove($command)) {
            return new CommandResult(0);
        }

        // id -u / id -g already handled above; reach here only for unknowns.

        throw new RuntimeException('unsanctioned staging command: '.$command);
    }

    private function isPlainMkdir(string $command): bool
    {
        return preg_match('/^mkdir -p( .*)?$/', $command) === 1;
    }

    private function isConditionalStagingMove(string $command): bool
    {
        return str_starts_with($command, 'if [ -e ') && str_contains($command, 'echo MOVE');
    }

    public function disconnect(Server $server): void {}
}

function stagingRootTreeSanctioned(string $command): bool
{
    return (str_contains($command, 'docker run --rm')
            && str_contains($command, '--entrypoint sh')
            && str_contains($command, 'mkdir -p')
            && str_contains($command, 'chown'))
        || (str_contains($command, 'docker run --rm')
            && str_contains($command, '--entrypoint rm')
            && preg_match("/-v '([^']+)':'\\1'/", $command) === 1
            && preg_match("/-rf '[^']+'/", $command) === 1);
}

function makeVerificationStackSubject(string $project = 'myapp', string $workingDir = '/srv/myapp'): RestoreTestSubject
{
    return new RestoreTestSubject(
        kind: RestoreTestSubjectKind::Stack,
        key: $project."\0".$workingDir,
        displayName: $project,
        applications: collect([
            Application::factory()->make([
                'compose_project' => $project,
                'compose_working_dir' => $workingDir,
            ]),
        ]),
        size: 1024,
    );
}

it('stages the rewritten compose file and the verification override under the scratch verification dir', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - ./data:/app/data\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        ['/srv/myapp/data' => '/mnt/restore/run-1/srv/myapp/data'],
        ['web' => 'nginx:latest'],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $composeDir = '/mnt/restore/run-1/verification/compose';

    expect($project['slug'])->toBe('stratum-verify-7-42-myapp')
        ->and($project['deploy_path'])->toBe('/mnt/restore/run-1/verification')
        ->and($project['compose_dir'])->toBe($composeDir)
        ->and($project['files'])->toBe([
            ['source' => $composePath, 'destination' => $composeDir.'/docker-compose.yml'],
        ])
        ->and($project['env'])->toBeNull()
        ->and($project['volumes'])->toBe([])
        ->and($project['databases'])->toBe([]);

    $stagedPath = $composeDir.'/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['volumes'][0])
        ->toBe('/mnt/restore/run-1/srv/myapp/data:/app/data');

    $network = $staged['services']['web']['networks'][0];
    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['networks'][$network]['internal'])->toBeTrue();

    expect(collect($executor->commands)->contains(fn (string $command): bool => str_contains($command, 'docker ')))
        ->toBeFalse('verification staging must not start containers');

    expect(collect($executor->rootTreeCommands)->every(fn (string $command): bool => stagingRootTreeSanctioned($command)))
        ->toBeTrue('verification staging root-tree commands must only be sanctioned boundary-prep shapes');
});

it('copies the restored .env and carries volumes and databases into the project and override', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $envPath = '/mnt/restore/run-1/srv/myapp/.env';
    $yaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:16\n";

    $executor = new StackVerificationFakeExecutor([
        $composePath => $yaml,
        $envPath => "APP_KEY=base64:abc\n",
    ]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $volumes = [[
        'key' => 'db_data',
        'source' => '/mnt/restore/run-1/srv/myapp/dbdata',
        'destination' => '/mnt/restore/run-1/verification/volumes/db-data',
    ]];

    $expectedVolumes = [[
        'key' => 'db_data',
        'source' => '/mnt/restore/run-1/srv/myapp/dbdata',
        'destination' => '/mnt/restore/run-1/srv/myapp/dbdata',
    ]];
    $databases = [[
        'service' => 'db',
        'engine' => 'postgres',
        'database' => 'mydb',
        'user' => 'myuser',
        'password' => 'secret',
        'dump_source' => '/mnt/restore/run-1/dumps/db.sql',
        'dump_mount' => '/stratum-dumps',
    ]];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        [],
        $volumes,
        $envPath,
        $databases,
        'myapp',
        '/srv/myapp',
    );

    $composeDir = '/mnt/restore/run-1/verification/compose';

    expect($project['env'])->toBe([
        'source' => $envPath,
        'destination' => $composeDir.'/.env',
    ])
        ->and($project['volumes'])->toBe($expectedVolumes)
        ->and($project['databases'])->toBe($databases)
        ->and($project['verification'])->toBeTrue();

    expect($executor->files)->toHaveKey($composeDir.'/.env')
        ->and($executor->files[$composeDir.'/.env'])->toBe("APP_KEY=base64:abc\n");

    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['services']['db']['volumes'])
        ->toBe(['/mnt/restore/run-1/dumps:/stratum-dumps:ro'])
        ->and($override['volumes']['db_data']['driver_opts'])->toBe([
            'type' => 'none',
            'o' => 'bind',
            'device' => '/mnt/restore/run-1/srv/myapp/dbdata',
        ]);

    expect(collect($executor->commands)->contains(fn (string $command): bool => str_contains($command, ' mv ')))->toBeFalse();
});

it('includes the server id and run id in the slug so each run is unique', function (): void {
    $composePath = '/mnt/restore/run/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);
    $server = Server::factory()->make(['id' => 7]);
    $subject = makeVerificationStackSubject();

    $first = $builder->build($server, $subject, 1, '/mnt/restore/run', [$composePath => $yaml], [], [], [], null, [], 'myapp', '/srv/myapp');
    $second = $builder->build($server, $subject, 2, '/mnt/restore/run', [$composePath => $yaml], [], [], [], null, [], 'myapp', '/srv/myapp');

    expect($first['slug'])->toBe('stratum-verify-7-1-myapp')
        ->and($second['slug'])->toBe('stratum-verify-7-2-myapp')
        ->and($first['slug'])->not->toBe($second['slug']);
});

it('throws when the subject is not a Stack unit', function (): void {
    $executor = new StackVerificationFakeExecutor;
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $subject = new RestoreTestSubject(
        kind: RestoreTestSubjectKind::Application,
        key: 'app-1',
        displayName: 'standalone',
        applications: collect(),
        size: 0,
    );

    expect(fn () => $builder->build(
        Server::factory()->make(['id' => 1]),
        $subject,
        1,
        '/mnt/restore/run',
        [],
        [],
        [],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    ))->toThrow(RuntimeException::class);

    expect($executor->commands)->toBe([]);
});

it('keeps deploy staging unchanged when no verification options are passed', function (): void {
    $composePath = '/mnt/restore/deploy/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - ./data:/app/data\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $deployPath = '/mnt/deploy/stratum-1-demo';
    $composeDir = $deployPath.'/compose';

    $project = [
        'project' => 'demo',
        'working_dir' => '/srv/app',
        'slug' => 'stratum-1-demo',
        'deploy_path' => $deployPath,
        'compose_dir' => $composeDir,
        'files' => [['source' => $composePath, 'destination' => $composeDir.'/docker-compose.yml']],
        'env' => null,
        'services' => [],
        'binds' => [[
            'host_path' => '/srv/app/data',
            'source' => '/mnt/restore/deploy/srv/app/data',
            'destination' => $deployPath.'/data/srv/app/data',
            'move' => true,
        ]],
        'volumes' => [[
            'key' => 'db_data',
            'source' => '/mnt/restore/deploy/volumes/db_data',
            'destination' => $deployPath.'/volumes/db-data',
        ]],
        'databases' => [[
            'service' => 'db',
            'engine' => 'postgres',
            'database' => 'mydb',
            'user' => 'myuser',
            'password' => 'secret',
            'dump_source' => '/mnt/restore/deploy/dumps/db.sql',
            'dump_mount' => '/stratum-dumps',
        ]],
        'error' => null,
    ];

    (new DeployBundleBuilder($executor))->stage(Server::factory()->make(['id' => 1]), $project);

    $stagedPath = $composeDir.'/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['volumes'][0])
        ->toBe($deployPath.'/data/srv/app/data:/app/data')
        ->and($staged['services']['web'])->not->toHaveKey('networks');

    $overridePath = $deployPath.'/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['volumes']['db_data']['driver_opts']['device'])->toBe($deployPath.'/volumes/db-data')
        ->and($override)->not->toHaveKey('networks');
});

it('stages no /stratum-dumps mount when a database entry has an empty dump_source, while a dump path still stages its directory', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:16\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    // Entry with an empty dump_source must not stage a dump mount.
    $databasesEmpty = [[
        'service' => 'db',
        'engine' => 'postgres',
        'database' => 'mydb',
        'user' => 'myuser',
        'password' => 'secret',
        'dump_source' => '',
        'dump_mount' => '/stratum-dumps',
    ]];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        [],
        [],
        null,
        $databasesEmpty,
        'myapp',
        '/srv/myapp',
    );

    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    // No /stratum-dumps mount staged for the empty dump_source entry.
    $dbVolumes = $override['services']['db']['volumes'] ?? [];
    expect(implode("\n", $dbVolumes))->not->toContain('/stratum-dumps');

    // An entry with a dump path still stages its directory at /stratum-dumps.
    $executor2 = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder2 = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor2), new ComposeInputResolver);

    $databasesWithPath = [[
        'service' => 'db',
        'engine' => 'postgres',
        'database' => 'mydb',
        'user' => 'myuser',
        'password' => 'secret',
        'dump_source' => '/mnt/restore/run-1/dumps/db.sql',
        'dump_mount' => '/stratum-dumps',
    ]];

    $builder2->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        [],
        [],
        null,
        $databasesWithPath,
        'myapp',
        '/srv/myapp',
    );

    $override2 = Yaml::parse($executor2->files[$overridePath]);
    expect($override2['services']['db']['volumes'])
        ->toBe(['/mnt/restore/run-1/dumps:/stratum-dumps:ro']);
});

it('stages run-scoped volume names in the verification override for a name-pinned base compose', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\nvolumes:\n  db_data:\n    name: prod-uuid_db_data\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $volumes = [[
        'key' => 'db_data',
        'source' => '/mnt/restore/run-1/srv/myapp/dbdata',
        'destination' => '/mnt/restore/run-1/verification/volumes/db-data',
    ]];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        [],
        $volumes,
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['volumes']['db_data']['name'])->toBe($project['slug'].'_db_data')
        ->and($override['volumes']['db_data']['driver_opts']['device'])->toBe('/mnt/restore/run-1/srv/myapp/dbdata');

    expect(json_encode($override))->not->toContain('prod-uuid_db_data');
});

it('pins mem_limit and cpus from config on every staged verification service', function (): void {
    config([
        'restore.scratch_memory_limit' => '256m',
        'restore.scratch_cpu_limit' => '0.5',
    ]);

    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:16\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        [],
        [],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $stagedPath = '/mnt/restore/run-1/verification/compose/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['mem_limit'])->toBe('256m')
        ->and($staged['services']['web']['cpus'])->toBe('0.5')
        ->and($staged['services']['db']['mem_limit'])->toBe('256m')
        ->and($staged['services']['db']['cpus'])->toBe('0.5');
});

it('falls back to 1g and 1.0 when config caps are invalid', function (): void {
    config([
        'restore.scratch_memory_limit' => '512m; touch /tmp/pwned',
        'restore.scratch_cpu_limit' => 'all of them',
    ]);

    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres:16\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        [],
        [],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $stagedPath = '/mnt/restore/run-1/verification/compose/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['mem_limit'])->toBe('1g')
        ->and($staged['services']['web']['cpus'])->toBe('1.0')
        ->and($staged['services']['db']['mem_limit'])->toBe('1g')
        ->and($staged['services']['db']['cpus'])->toBe('1.0');
});

it('stages a non-restored volume as name-only and a restored volume with bind driver_opts', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $volumes = [
        [
            'key' => 'restored_vol',
            'source' => '/mnt/restore/run-1/srv/myapp/restored',
            'destination' => '/mnt/restore/run-1/verification/volumes/restored',
            'restored' => true,
        ],
        [
            'key' => 'empty_vol',
            'source' => '/mnt/restore/run-1/srv/myapp/empty',
            'destination' => '/mnt/restore/run-1/verification/volumes/empty',
            'restored' => false,
        ],
    ];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        [],
        $volumes,
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['volumes']['empty_vol'])->toBe(['name' => $project['slug'].'_empty_vol'])
        ->and($override['volumes']['restored_vol']['name'])->toBe($project['slug'].'_restored_vol')
        ->and($override['volumes']['restored_vol']['driver_opts']['device'])->toBe('/mnt/restore/run-1/srv/myapp/restored');
});

it('drops unrestored bind mounts in the staged verification compose while restoring rewritten binds', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n      - ./data:/app/data\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        ['/etc/localtime' => '/mnt/restore/run-1/etc/localtime', '/srv/myapp/data' => '/mnt/restore/run-1/srv/myapp/data'],
        ['web' => 'nginx:latest'],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
        ['/etc/localtime'],
    );

    $stagedPath = '/mnt/restore/run-1/verification/compose/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['volumes'])->toBe([
        '/mnt/restore/run-1/srv/myapp/data:/app/data',
    ]);
});

it('uses only the passed project name and working dir, never the subject displayName or key fallback', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    // Applications carry no compose_project; the subject's displayName/key must
    // not leak into the staged project.
    $subject = new RestoreTestSubject(
        kind: RestoreTestSubjectKind::Stack,
        key: 'some-key'."\0".'some-dir',
        displayName: 'Some Stack',
        applications: collect([
            Application::factory()->make([
                'compose_project' => null,
                'compose_working_dir' => null,
            ]),
        ]),
        size: 1024,
    );

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        $subject,
        42,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        [],
        ['web' => 'nginx:latest'],
        [],
        null,
        [],
        'passed-project',
        '/passed/dir',
    );

    expect($project['project'])->toBe('passed-project')
        ->and($project['working_dir'])->toBe('/passed/dir')
        ->and($project['slug'])->toBe('stratum-verify-7-42-passed-project')
        ->and($project['slug'])->not->toContain('some-stack')
        ->and($project['slug'])->not->toContain('some-key');
});

it('stages the compose file with digest image when images map has digest reference', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx:latest\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $images = ['web' => 'nginx@sha256:abcdef1234567890abcdef1234567890abcdef12'];

    $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        [],
        $images,
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    $stagedPath = '/mnt/restore/run-1/verification/compose/docker-compose.yml';
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);

    expect($staged['services']['web']['image'])->toBe('nginx@sha256:abcdef1234567890abcdef1234567890abcdef12');
});

it('stages empty bind mounts as run-scoped named volumes in the override and references the key in the compose', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /var/lib/empty-dir:/app/data\n      - ./data:/app/config\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $emptyBindMounts = ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5'];
    // bindMap is restored binds only; empty bind mounts are not mapped.
    $bindMap = [
        '/srv/myapp/data' => '/mnt/restore/run-1/srv/myapp/data',
    ];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        $bindMap,
        ['web' => 'nginx:latest'],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
        [],
        $emptyBindMounts,
    );

    $composeDir = '/mnt/restore/run-1/verification/compose';
    $stagedPath = $composeDir.'/docker-compose.yml';
    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';

    // 1. Staged compose references the generated key
    expect($executor->files)->toHaveKey($stagedPath);
    $staged = Yaml::parse($executor->files[$stagedPath]);
    expect($staged['services']['web']['volumes'])->toContain('bind_a1b2c3d4e5:/app/data');
    expect($staged['services']['web']['volumes'])->toContain('/mnt/restore/run-1/srv/myapp/data:/app/config');

    // 2. Override declares the run-scoped volume name (name-only, no driver_opts)
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);
    expect($override['volumes']['bind_a1b2c3d4e5'])->toBe(['name' => $project['slug'].'_bind_a1b2c3d4e5']);
    expect($override['volumes']['bind_a1b2c3d4e5'])->not->toHaveKey('driver_opts');
});

it('includes empty bind mounts in volume_names passed to stage', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $builder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);

    $emptyBindMounts = ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5', '/var/lib/other-dir' => 'bind_f6g7h8i9j0'];

    $project = $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        42,
        '/mnt/restore/run-1',
        [$composePath => $yaml],
        [],
        ['web' => 'nginx:latest'],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
        [],
        $emptyBindMounts,
    );

    // The slug is used to create run-scoped names
    $expectedSlug = $project['slug']; // stratum-verify-7-42-myapp

    // Check the override has the run-scoped names for empty bind mounts
    $overridePath = '/mnt/restore/run-1/verification/docker-compose.override.yml';
    expect($executor->files)->toHaveKey($overridePath);
    $override = Yaml::parse($executor->files[$overridePath]);

    expect($override['volumes']['bind_a1b2c3d4e5'])->toBe(['name' => $expectedSlug.'_bind_a1b2c3d4e5']);
    expect($override['volumes']['bind_f6g7h8i9j0'])->toBe(['name' => $expectedSlug.'_bind_f6g7h8i9j0']);
});

it('hands stratum_run to the bundle stage call for the compose rewriter', function (): void {
    $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
    $yaml = "services:\n  web:\n    image: nginx\n";

    $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
    $bundle = new class($executor) extends DeployBundleBuilder
    {
        public ?array $capturedOptions = null;

        public function stage(Server $target, array $project, ?array $verificationOptions = null, array &$droppedEnvFiles = []): array
        {
            $this->capturedOptions = $verificationOptions;

            return parent::stage($target, $project, $verificationOptions, $droppedEnvFiles);
        }
    };
    $builder = new StackVerificationProjectBuilder($bundle, new ComposeInputResolver);

    $runId = 42;

    $builder->build(
        Server::factory()->make(['id' => 7]),
        makeVerificationStackSubject(),
        $runId,
        '/mnt/restore/run-1/',
        [$composePath => $yaml],
        [],
        [],
        [],
        null,
        [],
        'myapp',
        '/srv/myapp',
    );

    expect($bundle->capturedOptions)->toBeArray()
        ->and($bundle->capturedOptions['stratum_run'] ?? null)->toBe($runId);
});

it('throws RuntimeException for an unrecognized staging command', function (): void {
    $executor = new StackVerificationFakeExecutor;
    $server = Server::factory()->make(['id' => 1]);

    expect(fn () => $executor->execute($server, 'rm -rf /tmp/x'))
        ->toThrow(RuntimeException::class, 'unsanctioned staging command: rm -rf /tmp/x');
});

it('rejects a rogue rm payload in the staging invariant', function (): void {
    $executor = new StackVerificationFakeExecutor;
    $executor->rootTreeCommands[] = 'docker run --rm -v /:/host --entrypoint rm some-image -rf /host/etc';

    $sanctioned = collect($executor->rootTreeCommands)->every(fn (string $command): bool => stagingRootTreeSanctioned($command));

    expect($sanctioned)->toBeFalse();
});

it('rejects a rm payload with a quoted destination but no mount (pre-1069 arm shape)', function (): void {
    // Discriminates the mount-requirement clause: a quoted -rf destination
    // alone must not be sanctioned without the -v backreference pairing.
    $command = "docker run --rm --entrypoint rm 'img' -rf '/etc'";

    expect(stagingRootTreeSanctioned($command))->toBeFalse();
});

it('rejects a rm payload whose mount pairing is violated', function (): void {
    // Discriminates the -v '([^']+):'\1' backreference: differing mount
    // paths must not be sanctioned.
    $command = "docker run --rm -v '/a':'/b' --entrypoint rm 'img' -rf '/b'";

    expect(stagingRootTreeSanctioned($command))->toBeFalse();
});

it('sanctions the real RootTree::remove command shape', function (): void {
    // Positive direction: the exact shape pinned at RootTreeTest's remove test.
    $command = "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/1/2/3'";

    expect(stagingRootTreeSanctioned($command))->toBeTrue();
});

it('rejects a sh payload that mkdirs without chowning', function (): void {
    // Discriminates the sh arm's chown requirement.
    $command = "docker run --rm -v '/a':'/a' --entrypoint sh 'img' mkdir -p '/x'";

    expect(stagingRootTreeSanctioned($command))->toBeFalse();
});

describe('StackVerificationProjectBuilder dropped env files threading', function (): void {
    it('threads dropped env files from stage through build', function (): void {
        $composePath = '/mnt/restore/run-1/srv/myapp/docker-compose.yml';
        $yaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - /data/coolify/source/.env.prod\n";

        $executor = new StackVerificationFakeExecutor([$composePath => $yaml]);
        $bundle = new class($executor) extends DeployBundleBuilder
        {
            public function stage(Server $target, array $project, ?array $verificationOptions = null, array &$droppedEnvFiles = []): array
            {
                return parent::stage($target, $project, $verificationOptions, $droppedEnvFiles);
            }
        };
        $builder = new StackVerificationProjectBuilder($bundle, new ComposeInputResolver);

        $dropped = [];
        $builder->build(
            Server::factory()->make(['id' => 7]),
            makeVerificationStackSubject(),
            42,
            '/mnt/restore/run-1/',
            [$composePath => $yaml],
            [],
            [],
            [],
            null,
            [],
            'myapp',
            '/srv/myapp',
            [],
            [],
            $dropped,
        );

        expect($dropped)->not->toBe([])
            ->and($dropped[0]['path'])->toBe('/data/coolify/source/.env.prod');
    });
});
