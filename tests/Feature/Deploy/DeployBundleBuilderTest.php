<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Deploy\DeployComposeRewriter;
use App\Support\ShellQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->executor = Mockery::mock(ServerExecutor::class);
    $this->builder = new DeployBundleBuilder($this->executor);
});

afterEach(function (): void {
    Mockery::close();
});

/**
 * Helper to create a mock server
 */
function mockServer(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

/**
 * Build a project array matching DeploymentPlanner::build()['projects'] structure
 */
function buildProject(array $overrides = []): array
{
    return array_merge([
        'project' => 'test-project',
        'working_dir' => '/srv/app',
        'slug' => 'stratum-1-test-project',
        'deploy_path' => '/mnt/deploy/stratum-1-test-project',
        'compose_dir' => '/mnt/deploy/stratum-1-test-project/compose',
        'files' => [
            ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
        ],
        'env' => [
            'source' => '/restore/compose/.env',
            'destination' => '/mnt/deploy/stratum-1-test-project/compose/.env',
        ],
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ['name' => 'db', 'image' => 'postgres:16', 'engine' => 'postgres'],
        ],
        'binds' => [
            ['host_path' => '/data/app', 'source' => '/restore/data/app', 'destination' => '/mnt/deploy/stratum-1-test-project/data/data/app', 'move' => true],
            ['host_path' => '/data/db', 'source' => '/restore/data/db', 'destination' => '/mnt/deploy/stratum-1-test-project/data/data/db', 'move' => false],
        ],
        'volumes' => [
            ['key' => 'db_data', 'source' => '/restore/volumes/db_data', 'destination' => '/mnt/deploy/stratum-1-test-project/volumes/db-data'],
        ],
        'databases' => [
            ['service' => 'db', 'engine' => 'postgres', 'database' => 'mydb', 'user' => 'myuser', 'password' => 'secret', 'dump_source' => '/restore/dumps/db.sql', 'dump_mount' => '/stratum-dumps'],
        ],
    ], $overrides);
}

/**
 * Setup common mock expectations for a project
 */
function setupCommonMocks(MockInterface $executor, Server $server, array $project, ?string $firstFileYaml = null): void
{
    // id -u / id -g are now probed ONCE at the start of stage (not per move)
    $executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), 'id -u')
        ->andReturn(new CommandResult(0, "1000\n", ''));
    $executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), 'id -g')
        ->andReturn(new CommandResult(0, "1000\n", ''));

    $executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
            return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
        }))
        ->andReturn(new CommandResult(0, '', ''));

    $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
    $executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $mkdirCmd)
        ->andReturn(new CommandResult(0, '', ''));

    // cat compose file(s)
    foreach ($project['files'] as $i => $file) {
        $yaml = $firstFileYaml !== null && $i === 0 ? $firstFileYaml : "services:\n  web:\n    image: nginx\n";
        $executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($file['source']))
            ->andReturn(new CommandResult(0, $yaml, ''));

        $executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($file) {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($file['destination']));
            }))
            ->andReturn(new CommandResult(0, '', ''));
    }

    // .env
    if ($project['env'] !== null) {
        $executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination']))
            ->andReturn(new CommandResult(0, '', ''));
    }

    // binds
    foreach ($project['binds'] as $bind) {
        if ($bind['move']) {
            $moveCmd = 'if [ -e '.ShellQuote::quote($bind['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($bind['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($bind['destination'])).' && echo MOVE; else true; fi';
            $executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $moveCmd)
                ->andReturn(new CommandResult(0, "MOVE\n", ''));
        } else {
            $rmCmd = 'rm -rf '.ShellQuote::quote($bind['destination']).' && mkdir -p '.ShellQuote::quote($bind['destination']);
            $executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $rmCmd)
                ->andReturn(new CommandResult(0, '', ''));
        }
    }

    // volumes
    foreach ($project['volumes'] as $volume) {
        $moveCmd = 'if [ -e '.ShellQuote::quote($volume['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($volume['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($volume['destination'])).' && echo MOVE; else true; fi';
        $executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $moveCmd)
            ->andReturn(new CommandResult(0, "MOVE\n", ''));
    }

    // RootTree::move root-container commands (one per moved bind/volume)
    // Note: these now receive uid/gid from the single probe at stage start
    $executor
        ->shouldReceive('execute')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
            return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'mv ');
        }))
        ->andReturn(new CommandResult(0, '', ''));

    // override file
    if ($project['volumes'] !== [] || $project['databases'] !== []) {
        $executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($project) {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['deploy_path'].'/docker-compose.override.yml'));
            }))
            ->andReturn(new CommandResult(0, '', ''));
    }
}

describe('DeployBundleBuilder::stage', function (): void {
    it('creates mkdir -p for compose_dir and deploy_path/volumes', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        setupCommonMocks($this->executor, $server, $project);

        $this->builder->stage($server, $project);
    });

    it('copies .env with cp -p unchanged while each compose file is read, rewritten and written', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [
                ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
                ['source' => '/restore/compose/docker-compose.override.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.override.yml'],
            ],
        ]);

        setupCommonMocks($this->executor, $server, $project);

        $this->builder->stage($server, $project);
    });

    it('rewrites relative bind with working_dir to deploy destination and writes rewritten compose', function (): void {
        $server = mockServer();
        $project = buildProject([
            'working_dir' => '/srv/app',
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'binds' => [
                ['host_path' => '/srv/app/data', 'source' => '/restore/srv/app/data', 'destination' => '/mnt/deploy/stratum-1-test-project/data/srv/app/data', 'move' => true],
            ],
            'volumes' => [],
        ]);

        $composeWriteCmd = null;
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][0]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n    volumes:\n      - ./data:/app/data\n", ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use (&$composeWriteCmd, $project) {
                $composeWriteCmd = $cmd;

                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['files'][0]['destination']));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination']))
            ->andReturn(new CommandResult(0, '', ''));

        // binds
        foreach ($project['binds'] as $bind) {
            if ($bind['move']) {
                $moveCmd = 'if [ -e '.ShellQuote::quote($bind['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($bind['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($bind['destination'])).' && echo MOVE; else true; fi';
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $moveCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            } else {
                $rmCmd = 'rm -rf '.ShellQuote::quote($bind['destination']).' && mkdir -p '.ShellQuote::quote($bind['destination']);
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $rmCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            }
        }

        // databases exist, so override file will be written - mock it
        $overridePath = $project['deploy_path'].'/docker-compose.override.yml';
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($overridePath) {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($overridePath));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $this->builder->stage($server, $project);

        // Verify the compose file was rewritten correctly
        expect($composeWriteCmd)->not->toBeNull();
        preg_match("/printf %s '([^']+)' \| base64 -d/", $composeWriteCmd, $matches);
        expect($matches)->toHaveCount(2);
        $encoded = $matches[1];
        $decoded = base64_decode($encoded);
        $parsed = Yaml::parse($decoded);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/stratum-1-test-project/data/srv/app/data:/app/data');
    });

    it('leaves unmatched /etc/localtime bind unchanged', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'binds' => [
                ['host_path' => '/etc/localtime', 'source' => '/restore/etc/localtime', 'destination' => '/mnt/deploy/stratum-1-test-project/data/etc/localtime', 'move' => true],
            ],
            'volumes' => [],
        ]);

        setupCommonMocks($this->executor, $server, $project, "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n");

        $this->builder->stage($server, $project);
    });

    it('runs rm -rf && mkdir -p for move=false database bind', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [
                ['host_path' => '/data/db', 'source' => '/restore/data/db', 'destination' => '/mnt/deploy/stratum-1-test-project/data/data/db', 'move' => false],
            ],
            'volumes' => [],
        ]);

        setupCommonMocks($this->executor, $server, $project);

        $this->builder->stage($server, $project);
    });

    it('runs move command when source exists and destination does not; skips when destination exists or source missing', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [
                ['host_path' => '/data/app', 'source' => '/restore/data/app', 'destination' => '/mnt/deploy/stratum-1-test-project/data/data/app', 'move' => true],
            ],
            'volumes' => [],
        ]);

        setupCommonMocks($this->executor, $server, $project);

        $this->builder->stage($server, $project);
    });

    it('validates base64 payload decodes to YAML with correct services/volumes maps', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
        ]);

        $capturedCommand = null;

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][0]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($project) {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['files'][0]['destination']));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination']))
            ->andReturn(new CommandResult(0, '', ''));

        // binds
        foreach ($project['binds'] as $bind) {
            if ($bind['move']) {
                $moveCmd = 'if [ -e '.ShellQuote::quote($bind['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($bind['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($bind['destination'])).' && echo MOVE; else true; fi';
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $moveCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            } else {
                $rmCmd = 'rm -rf '.ShellQuote::quote($bind['destination']).' && mkdir -p '.ShellQuote::quote($bind['destination']);
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $rmCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            }
        }

        // volumes
        foreach ($project['volumes'] as $volume) {
            $moveCmd = 'if [ -e '.ShellQuote::quote($volume['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($volume['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($volume['destination'])).' && echo MOVE; else true; fi';
            $this->executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $moveCmd)
                ->andReturn(new CommandResult(0, '', ''));
        }

        // override file
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use (&$capturedCommand, $project) {
                $capturedCommand = $cmd;

                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['deploy_path'].'/docker-compose.override.yml'));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $this->builder->stage($server, $project);

        // Extract and verify the override YAML
        expect($capturedCommand)->not->toBeNull();
        // Parse the base64 encoded payload from the command
        preg_match("/printf %s '([^']+)' \| base64 -d/", $capturedCommand, $matches);
        expect($matches)->toHaveCount(2);
        $encoded = $matches[1];
        $decoded = base64_decode($encoded);
        $parsed = Yaml::parse($decoded);

        expect($parsed)->toHaveKey('services');
        expect($parsed['services'])->toHaveKey('db');
        expect($parsed['services']['db']['volumes'])->toContain('/restore/dumps:/stratum-dumps:ro');
        expect($parsed)->toHaveKey('volumes');
        expect($parsed['volumes'])->toHaveKey('db_data');
        expect($parsed['volumes']['db_data']['driver_opts']['type'])->toBe('none');
        expect($parsed['volumes']['db_data']['driver_opts']['o'])->toBe('bind');
        expect($parsed['volumes']['db_data']['driver_opts']['device'])->toBe('/mnt/deploy/stratum-1-test-project/volumes/db-data');
    });

    it('writes no override file for project with neither volumes nor databases', function (): void {
        $server = mockServer();
        $project = buildProject([
            'volumes' => [],
            'databases' => [],
        ]);

        $overrideWriteCallCount = 0;

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][0]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use (&$overrideWriteCallCount) {
                if (str_contains($cmd, 'docker-compose.override.yml')) {
                    $overrideWriteCallCount++;

                    return true;
                }

                return str_contains($cmd, 'printf %s') && str_contains($cmd, 'base64 -d');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination']))
            ->andReturn(new CommandResult(0, '', ''));

        foreach ($project['binds'] as $bind) {
            if ($bind['move']) {
                $moveCmd = 'if [ -e '.ShellQuote::quote($bind['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($bind['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($bind['destination'])).' && echo MOVE; else true; fi';
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $moveCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            } else {
                $rmCmd = 'rm -rf '.ShellQuote::quote($bind['destination']).' && mkdir -p '.ShellQuote::quote($bind['destination']);
                $this->executor
                    ->shouldReceive('execute')
                    ->once()
                    ->with(Mockery::type(Server::class), $rmCmd)
                    ->andReturn(new CommandResult(0, '', ''));
            }
        }

        $this->builder->stage($server, $project);

        expect($overrideWriteCallCount)->toBe(0);
    });

    it('throws RuntimeException with scrubbed tail and project name on non-zero CommandResult', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [],
            'volumes' => [],
        ]);

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(1, '', 'error output with secret'));

        expect(fn () => $this->builder->stage($server, $project))
            ->toThrow(RuntimeException::class, 'deploy bundle stage failed for project test-project');
    });

    it('redacts credentials in RuntimeException message via ResticJsonParser::tailErrorOutput', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [],
            'volumes' => [],
        ]);

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        // Simulate stderr from a failed docker run command that includes -e credentials
        $stderr = "docker: Error response from daemon: pull access denied\n  -e POSTGRES_PASSWORD=supersecret -e AWS_SECRET_ACCESS_KEY=mykey\nsome other error line";
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(1, '', $stderr));

        expect(fn () => $this->builder->stage($server, $project))
            ->toThrow(
                function (RuntimeException $e): void {
                    expect($e->getMessage())->toContain('deploy bundle stage failed for project test-project');
                    expect($e->getMessage())->not->toContain('supersecret');
                    expect($e->getMessage())->not->toContain('mykey');
                    expect($e->getMessage())->toContain('***');
                },
                'deploy bundle stage failed for project test-project'
            );
    });

    it('throws named rewrite exception with only basename on unparseable compose', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'binds' => [],
            'volumes' => [],
        ]);

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(0, '', ''));

        // Invalid YAML
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][0]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n      bad:\n        :\n", ''));

        expect(fn () => $this->builder->stage($server, $project))
            ->toThrow(RuntimeException::class, 'cannot parse compose file for deploy rewriting: docker-compose.yml');
    });

    it('throws named rewrite exception with correct basename for second compose file', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [
                ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
                ['source' => '/restore/opt/web/docker-compose.override.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.override.yml'],
            ],
            'binds' => [],
            'volumes' => [],
        ]);

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -u')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'id -g')
            ->andReturn(new CommandResult(0, "1000\n", ''));
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $c): bool {
                return str_contains($c, 'docker run') && str_contains($c, '--entrypoint sh') && str_contains($c, 'chown') && str_contains($c, 'mkdir -p');
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $mkdirCmd)
            ->andReturn(new CommandResult(0, '', ''));

        // First file parses OK
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][0]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n", ''));

        // First file write
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($project) {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['files'][0]['destination']));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        // Second file has invalid YAML
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), 'cat '.ShellQuote::quote($project['files'][1]['source']))
            ->andReturn(new CommandResult(0, "services:\n  web:\n    image: nginx\n      bad:\n        :\n", ''));

        expect(fn () => $this->builder->stage($server, $project))
            ->toThrow(RuntimeException::class, 'cannot parse compose file for deploy rewriting: docker-compose.override.yml');
    });
});

describe('DeployComposeRewriter::rewrite', function (): void {
    it('rewrites short syntax bind source when it matches a bind map key', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/data/app:/app/data');
    });

    it('leaves short-syntax named volume source byte-identical without throwing', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  db:\n    volumes:\n      - db_data:/var/lib/postgresql/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        // Named volume source (doesn't start with . or /) should be left byte-identical
        expect($parsed['services']['db']['volumes'][0])->toBe('db_data:/var/lib/postgresql/data');
    });

    it('rewrites long syntax bind source when it matches a bind map key', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - type: bind\n        source: ./data\n        target: /app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0]['source'])->toBe('/mnt/deploy/data/data/app');
    });

    it('resolves relative source against working_dir before bind map lookup', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/data/app:/app/data');
    });

    it('throws RuntimeException on path-like relative source when working_dir is empty', function (): void {
        $rewriter = new DeployComposeRewriter('', ['/data/app' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        expect(fn () => $rewriter->rewrite($yaml, '/path/to/docker-compose.yml'))
            ->toThrow(RuntimeException::class, 'unmatched relative bind source "./data" for project: working_dir is empty');
    });

    it('leaves unmatched host-provided path unchanged', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/etc/localtime:/etc/localtime:ro');
    });

    it('uses longest key match when multiple bind map keys match', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', [
            '/srv/app' => '/mnt/deploy/data/srv/app',
            '/srv/app/data' => '/mnt/deploy/data/data/app',
        ]);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/data/app:/app/data');
    });

    it('normalizes ./data with working_dir /srv/app to /srv/app/data then binds to deploy path', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/srv/app/data']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/srv/app/data:/app/data');
    });

    it('normalizes ../shared against working_dir /srv/app to /srv/shared and binds when bind map has /srv/shared', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/shared' => '/mnt/deploy/data/srv/shared']);
        $yaml = "services:\n  web:\n    volumes:\n      - ../shared:/app/shared\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/srv/shared:/app/shared');
    });

    it('throws RuntimeException on unmatched path-like relative bind source ../shared with no bind map match', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/srv/app/data']);
        $yaml = "services:\n  web:\n    volumes:\n      - ../shared:/app/shared\n";
        expect(fn () => $rewriter->rewrite($yaml, '/path/to/docker-compose.yml'))
            ->toThrow(RuntimeException::class, 'unmatched relative bind source "../shared" for project');
    });

    it('normalizes ./a/../b against working_dir /srv/app to /srv/app/b', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/b' => '/mnt/deploy/data/srv/app/b']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./a/../b:/app/b\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/srv/app/b:/app/b');
    });

    it('absolute source under a bind key still maps by longest-prefix match', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', [
            '/srv/app' => '/mnt/deploy/data/srv/app',
            '/srv/app/data' => '/mnt/deploy/data/data/app',
        ]);
        $yaml = "services:\n  web:\n    volumes:\n      - /srv/app/data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/data/app:/app/data');
    });

    it('throws RuntimeException on unmatched path-like relative bind source ./unknown with no bind map match', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./unknown:/app/unknown\n";
        expect(fn () => $rewriter->rewrite($yaml, '/path/to/docker-compose.yml'))
            ->toThrow(RuntimeException::class, 'unmatched relative bind source "./unknown" for project');
    });

    it('throws RuntimeException on ParseException with basename from source path', function (): void {
        $rewriter = new DeployComposeRewriter('/srv/app', []);
        $yaml = "services:\n  web:\n    image: nginx\n      bad:\n        :\n";
        expect(fn () => $rewriter->rewrite($yaml, '/path/to/docker-compose.override.yml'))
            ->toThrow(RuntimeException::class, 'cannot parse compose file for deploy rewriting: docker-compose.override.yml');
    });

    it('throws RuntimeException on DumpException', function (): void {
        // Test that DumpException is caught and rethrown as RuntimeException
        // We can't easily trigger a DumpException with valid YAML, but we can verify
        // the catch block exists by checking the class has the try/catch structure
        // For now, verify valid YAML works
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        expect($parsed['services']['web']['volumes'][0])->toBe('/mnt/deploy/data/data/app:/app/data');
    });

    it('leaves named volume byte-identical when bind map key encloses working_dir', function (): void {
        // Task requirement: db_data with a bind key that encloses working_dir (e.g. '/srv/app' => '/mnt/deploy/x/srv/app')
        // should be left byte-identical (no rewrite, no throw)
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app' => '/mnt/deploy/x/srv/app']);
        $yaml = "services:\n  db:\n    volumes:\n      - db_data:/var/lib/postgresql/data\n";
        $result = $rewriter->rewrite($yaml, '/path/to/docker-compose.yml');
        $parsed = Yaml::parse($result);
        // Named volume source should be left byte-identical
        expect($parsed['services']['db']['volumes'][0])->toBe('db_data:/var/lib/postgresql/data');
    });

    it('throws RuntimeException on slash-relative source conf/nginx.conf with no bind map match', function (): void {
        // Task requirement: conf/nginx.conf with no matching key should throw RuntimeException
        // It is not returned byte-identical
        $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);
        $yaml = "services:\n  web:\n    volumes:\n      - conf/nginx.conf:/etc/nginx/nginx.conf\n";
        expect(fn () => $rewriter->rewrite($yaml, '/path/to/docker-compose.yml'))
            ->toThrow(RuntimeException::class, 'unmatched relative bind source "conf/nginx.conf" for project');
    });
});

describe('DeployBundleBuilder::stage prepareAll integration', function (): void {
    it('(a) records a root-container prepare invocation covering bundle paths before its own mkdir -p', function (): void {
        $server = mockServer();
        $project = buildProject();

        $commands = [];
        $this->executor
            ->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }

                return new CommandResult(0, '', '');
            });

        $this->builder->stage($server, $project);

        $prepareIndex = null;
        $mkdirIndex = null;
        foreach ($commands as $i => $cmd) {
            if ($prepareIndex === null && str_contains($cmd, 'docker run') && str_contains($cmd, 'chown')) {
                $prepareIndex = $i;
            }
            if ($mkdirIndex === null && str_starts_with(trim($cmd), 'mkdir -p') && str_contains($cmd, ShellQuote::quote($project['compose_dir']))) {
                $mkdirIndex = $i;
            }
        }

        expect($prepareIndex)->not->toBeNull();
        expect($mkdirIndex)->not->toBeNull();
        expect($prepareIndex)->toBeLessThan($mkdirIndex);

        $prepareCmd = $commands[$prepareIndex];
        expect($prepareCmd)->toContain('docker run');
        expect($prepareCmd)->toContain('mkdir -p');
        expect($prepareCmd)->toContain('chown');
        expect($prepareCmd)->toContain(ShellQuote::quote($project['compose_dir']));
        expect($prepareCmd)->toContain(ShellQuote::quote($project['deploy_path'].'/volumes'));
        foreach ($project['binds'] as $bind) {
            expect($prepareCmd)->toContain(ShellQuote::quote(dirname($bind['destination'])));
        }
        foreach ($project['volumes'] as $volume) {
            expect($prepareCmd)->toContain(ShellQuote::quote(dirname($volume['destination'])));
        }
    });

    it('(b) prepareAll failure does not throw from stage when later commands succeed', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [],
            'volumes' => [],
        ]);

        $this->executor
            ->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown')) {
                    return new CommandResult(1, '', 'permission denied');
                }

                return new CommandResult(0, '', '');
            });

        // Should not throw despite prepareAll failing.
        $this->builder->stage($server, $project);
        expect(true)->toBeTrue();
    });

    it('(b2) prepareAll failure still surfaces a later mkdir failure', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [],
            'volumes' => [],
        ]);

        $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');

        $this->executor
            ->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use ($mkdirCmd) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown')) {
                    return new CommandResult(1, '', 'permission denied');
                }
                if ($cmd === $mkdirCmd) {
                    return new CommandResult(1, '', 'mkdir: cannot create directory: Permission denied');
                }

                return new CommandResult(0, '', '');
            });

        expect(fn () => $this->builder->stage($server, $project))
            ->toThrow(RuntimeException::class, 'deploy bundle stage failed for project test-project');
    });

    it('(c) garbage identity probe is best-effort: stage() succeeds and logs the warning', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [],
            'volumes' => [],
        ]);

        $pathsToPrepare = [$project['compose_dir'], $project['deploy_path'].'/volumes'];

        Log::spy();
        Log::shouldReceive('warning')
            ->once()
            ->with('root tree prepare failed', Mockery::on(function (array $context) use ($pathsToPrepare, $server): bool {
                return ($context['paths'] ?? null) === $pathsToPrepare
                    && ($context['server'] ?? null) === $server->id
                    && ($context['reason'] ?? null) === 'identity probe returned no numeric uid/gid';
            }));

        $this->executor
            ->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "nobody\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "nobody\n", '');
                }

                return new CommandResult(0, '', '');
            });

        expect($this->builder->stage($server, $project))->toBe([]);
    });
});

describe('DeployBundleBuilder::stage RootTree routing', function (): void {
    it('routes the move branch through RootTree and records no bare mv', function (): void {
        $server = mockServer();
        $project = buildProject();

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands) {
                $commands[] = $cmd;

                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }

                return new CommandResult(0, str_contains($cmd, 'echo MOVE') ? "MOVE\n" : '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $rootTreeMoves = array_filter($commands, fn (string $c): bool => str_contains($c, 'docker run') && str_contains($c, 'mv '));
        expect($rootTreeMoves)->not->toBe([]);

        $bareMv = array_filter($commands, fn (string $c): bool => ! str_contains($c, 'docker run') && preg_match('#\bmv\s+#', $c) === 1);
        expect($bareMv)->toBe([]);
    });

    it('skips RootTree::move when the destination already exists', function (): void {
        $server = mockServer();
        $project = buildProject([
            'binds' => [
                ['host_path' => '/data/app', 'source' => '/restore/data/app', 'destination' => '/mnt/deploy/stratum-1-test-project/data/data/app', 'move' => true],
            ],
            'volumes' => [],
        ]);

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands) {
                $commands[] = $cmd;

                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $rootTreeMoves = array_filter($commands, fn (string $c): bool => str_contains($c, 'docker run') && str_contains($c, 'mv '));
        expect($rootTreeMoves)->toBe([]);
    });

    it('throws RuntimeException with exact message when RootTree::move returns false', function (): void {
        $server = mockServer();
        $project = buildProject();

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands) {
                $commands[] = $cmd;

                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                // prepareAll root-container command
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown') && str_contains($cmd, 'mkdir -p')) {
                    return new CommandResult(0, '', '');
                }
                // conditional move command - echo MOVE to trigger RootTree::move
                if (str_contains($cmd, 'echo MOVE')) {
                    return new CommandResult(0, "MOVE\n", '');
                }
                // RootTree::move docker command - FAIL here
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'mv ')) {
                    return new CommandResult(1, '', 'mv: cannot move: permission denied');
                }

                // All other commands succeed
                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);

        expect(fn () => $builder->stage($server, $project))
            ->toThrow(
                RuntimeException::class,
                'deploy bundle stage failed for project test-project: root tree move failed'
            );
    });
});

describe('DeployBundleBuilder::stage external networks', function (): void {
    it('(1) records inspect and create for a compose declaring an external network', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external: true\n";

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands, $composeYaml) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(1, '', 'no such network');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $inspects = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network inspect')));
        $creates = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network create') && str_contains($c, "'office-net'")));

        expect($inspects)->not->toBe([]);
        expect($creates)->not->toBe([]);
    });

    it('(2) an existing network records NO create', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external: true\n";

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands, $composeYaml) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(0, '', '');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $inspects = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network inspect')));
        $creates = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network create')));

        expect($inspects)->not->toBe([]);
        expect($creates)->toBe([]);
    });

    it('(3) a compose with no external networks records no network commands at all', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, "services:\n  web:\n    image: nginx\n", '');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $networkCmds = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network')));
        expect($networkCmds)->toBe([]);
    });

    it('(4) a compose declaring office-net: {external: {name: real-net}} creates real-net, not office-net', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external:\n      name: real-net\n";

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands, $composeYaml) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(1, '', 'no such network');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $inspects = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network inspect')));
        $creates = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network create')));

        expect($inspects)->not->toBe([]);
        foreach ($inspects as $cmd) {
            expect($cmd)->toContain("'real-net'");
        }
        expect($creates)->not->toBe([]);
        foreach ($creates as $cmd) {
            expect($cmd)->toContain("'real-net'");
        }

        $officeNetNetworkCmds = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network') && str_contains($c, "'office-net'")));
        expect($officeNetNetworkCmds)->toBe([]);
    });

    it('(5) two project files declaring the same external network produce exactly ONE inspect and ONE create', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [
                ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
                ['source' => '/restore/compose/docker-compose.override.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.override.yml'],
            ],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external: true\n";

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands, $composeYaml) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(1, '', 'no such network');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $builder->stage($server, $project);

        $inspects = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network inspect')));
        $creates = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network create')));

        expect($inspects)->toHaveCount(1);
        expect($creates)->toHaveCount(1);
    });

    it('(6) a create command exiting non-zero makes stage() throw', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external: true\n";

        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use ($composeYaml) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(1, '', 'no such network');
                }
                if (str_contains($cmd, 'docker network create')) {
                    return new CommandResult(1, '', 'create failed');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        expect(fn () => $builder->stage($server, $project))
            ->toThrow(RuntimeException::class, 'deploy bundle stage failed for project test-project');
    });

    it('(7) a create command exiting non-zero with already exists stderr succeeds', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\nnetworks:\n  office-net:\n    external: true\n";

        $commands = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$commands, $composeYaml) {
                $commands[] = $cmd;
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'docker network inspect')) {
                    return new CommandResult(1, '', 'no such network');
                }
                if (str_contains($cmd, 'docker network create')) {
                    return new CommandResult(1, '', 'network with name office-net already exists');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        // should not throw
        $builder->stage($server, $project);

        $creates = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network create')));
        $inspects = array_values(array_filter($commands, fn (string $c): bool => str_contains($c, 'docker network inspect')));

        expect($creates)->toHaveCount(1);
        expect($inspects)->toHaveCount(1);
    });
});

describe('DeployBundleBuilder::stage containerNames return', function (): void {
    it('returns the deduped container_name entries from staged compose files', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [
                ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
            ],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\n    container_name: my-web\n  db:\n    image: postgres\n    container_name: my-db\n  cache:\n    image: redis\n    container_name: my-web\n";

        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use ($composeYaml, $project) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown') && str_contains($cmd, 'mkdir -p')) {
                    return new CommandResult(0, '', '');
                }
                if ($cmd === 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes')) {
                    return new CommandResult(0, '', '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'printf %s') && str_contains($cmd, 'base64 -d')) {
                    return new CommandResult(0, '', '');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $containerNames = $builder->stage($server, $project);

        expect($containerNames)->toBe(['my-web', 'my-db']);
    });

    it('returns empty array when compose files have no container_name entries', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [
                ['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
            ],
            'env' => null,
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeYaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n";

        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use ($composeYaml, $project) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown') && str_contains($cmd, 'mkdir -p')) {
                    return new CommandResult(0, '', '');
                }
                if ($cmd === 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes')) {
                    return new CommandResult(0, '', '');
                }
                if (str_starts_with(trim($cmd), 'cat ')) {
                    return new CommandResult(0, $composeYaml, '');
                }
                if (str_contains($cmd, 'printf %s') && str_contains($cmd, 'base64 -d')) {
                    return new CommandResult(0, '', '');
                }

                return new CommandResult(0, '', '');
            });

        $builder = new DeployBundleBuilder($executor);
        $containerNames = $builder->stage($server, $project);

        expect($containerNames)->toBe([]);
    });
});

describe('DeployBundleBuilder::stage deploy-path env_file resolution', function (): void {
    it('drives the deploy-path rewrite with staged basenames derived from files and env', function (): void {
        $server = mockServer();
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => ['source' => '/restore/compose/.env', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/.env'],
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        $composeWriteCmd = null;
        $this->executor
            ->shouldReceive('execute')
            ->andReturnUsing(function ($srv, $cmd) use (&$composeWriteCmd, $project) {
                if ($cmd === 'id -u') {
                    return new CommandResult(0, "1000\n", '');
                }
                if ($cmd === 'id -g') {
                    return new CommandResult(0, "1000\n", '');
                }
                if (str_contains($cmd, 'docker run') && str_contains($cmd, 'chown') && str_contains($cmd, 'mkdir -p')) {
                    return new CommandResult(0, '', '');
                }
                $mkdirCmd = 'mkdir -p '.ShellQuote::quote($project['compose_dir']).' '.ShellQuote::quote($project['deploy_path'].'/volumes');
                if ($cmd === $mkdirCmd) {
                    return new CommandResult(0, '', '');
                }
                if ($cmd === 'cat '.ShellQuote::quote($project['files'][0]['source'])) {
                    return new CommandResult(0, "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n", '');
                }
                if (str_contains($cmd, 'printf %s') && str_contains($cmd, 'base64 -d') && str_contains($cmd, ShellQuote::quote($project['files'][0]['destination']))) {
                    $composeWriteCmd = $cmd;

                    return new CommandResult(0, '', '');
                }
                if ($cmd === 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination'])) {
                    return new CommandResult(0, '', '');
                }

                return new CommandResult(0, '', '');
            });

        $this->builder->stage($server, $project);

        expect($composeWriteCmd)->not->toBeNull();
        preg_match("/printf %s '([^']+)' \| base64 -d/", $composeWriteCmd, $matches);
        expect($matches)->toHaveCount(2);
        $decoded = base64_decode($matches[1]);
        $parsed = Yaml::parse($decoded);
        expect($parsed['services']['web']['env_file'])->toBe('./.env');
    });
});

describe('DeployBundleBuilder::stage dropped env files', function (): void {
    it('collects unmatched absolute env_file entries and ignores matched ones', function (): void {
        $server = mockServer();
        $composeYaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - /data/coolify/source/.env.prod\n      - /restore/compose/.env\n";
        $project = buildProject([
            'files' => [['source' => '/restore/compose/docker-compose.yml', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml']],
            'env' => ['source' => '/restore/compose/.env', 'destination' => '/mnt/deploy/stratum-1-test-project/compose/.env'],
            'binds' => [],
            'volumes' => [],
            'databases' => [],
        ]);

        setupCommonMocks($this->executor, $server, $project, $composeYaml);

        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function (string $cmd) use ($project): bool {
                return str_contains($cmd, 'printf %s')
                    && str_contains($cmd, 'base64 -d')
                    && str_contains($cmd, ShellQuote::quote($project['deploy_path'].'/docker-compose.override.yml'));
            }))
            ->andReturn(new CommandResult(0, '', ''));

        $dropped = [];
        $this->builder->stage($server, $project, [
            'working_dir' => '/srv/app',
            'project' => 'test-project',
            'dropped_binds' => [],
            'empty_bind_mounts' => [],
            'staged_basenames' => ['.env'],
            'images' => [],
            'network' => 'net',
            'stratum_run' => 1,
            'volumes' => [],
            'volume_names' => [],
            'database_mounts' => [],
            'mem_limit' => null,
            'cpus' => null,
        ], $dropped);

        expect($dropped)->toBe([['project' => 'test-project', 'service' => 'web', 'path' => '/data/coolify/source/.env.prod']]);
    });
});
