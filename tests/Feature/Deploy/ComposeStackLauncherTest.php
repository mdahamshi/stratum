<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;

uses(RefreshDatabase::class);

/**
 * Recording executor that captures all execute calls for verification
 */
class RecordingExecutor implements ServerExecutor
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

beforeEach(function (): void {
    $this->executor = new RecordingExecutor;
    $this->compose = new ComposeCommandBuilder;
    $this->probe = Mockery::mock(RemoteContainerProbe::class);
    $this->launcher = new ComposeStackLauncher($this->executor, $this->compose, $this->probe);

    Config::set('deploy.up_timeout_seconds', 900);
    Config::set('deploy.db_poll_interval_ms', 2000);
    Config::set('deploy.log_tail_lines', 200);
});

afterEach(function (): void {
    Mockery::close();
});

/**
 * Helper to create a mock server
 */
function mockServerForLauncher(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

/**
 * Build a project array matching DeploymentPlanner::build()['projects'] structure
 */
function buildLauncherProject(array $overrides = []): array
{
    return array_merge([
        'slug' => 'stratum-1-test-project',
        'deploy_path' => '/mnt/deploy/stratum-1-test-project',
        'compose_dir' => '/mnt/deploy/stratum-1-test-project/compose',
        'files' => [
            ['destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
        ],
        'env' => [
            'destination' => '/mnt/deploy/stratum-1-test-project/compose/.env',
        ],
        'volumes' => [],
        'databases' => [],
    ], $overrides);
}

describe('ComposeStackLauncher::assertNotRunning', function (): void {
    it('throws RuntimeException when ps -q returns non-empty output', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $psCmd = $this->compose->build($project, 'ps -q');
        $this->executor->responses = [
            new CommandResult(0, "container-id-1\ncontainer-id-2\n", ''),
        ];

        expect(fn () => $this->launcher->assertNotRunning($server, $project))
            ->toThrow(RuntimeException::class, 'project stratum-1-test-project already has running containers');

        expect($this->executor->executed)->toHaveCount(1);
        expect($this->executor->executed[0]['command'])->toBe($psCmd);
        expect($this->executor->executed[0]['timeout'])->toBe(60);
    });

    it('allows stopped containers (empty ps -q output)', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $psCmd = $this->compose->build($project, 'ps -q');
        $this->executor->responses = [
            new CommandResult(0, '', ''),
        ];

        $this->launcher->assertNotRunning($server, $project);

        expect($this->executor->executed)->toHaveCount(1);
        expect($this->executor->executed[0]['command'])->toBe($psCmd);
        expect($this->executor->executed[0]['timeout'])->toBe(60);
    });

    it('allows whitespace-only ps -q output', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $psCmd = $this->compose->build($project, 'ps -q');
        $this->executor->responses = [
            new CommandResult(0, "   \n\t\n", ''),
        ];

        $this->launcher->assertNotRunning($server, $project);

        expect($this->executor->executed)->toHaveCount(1);
        expect($this->executor->executed[0]['command'])->toBe($psCmd);
    });

    it('throws RuntimeException with compose error text when ps -q exits non-zero', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $this->executor->responses = [
            new CommandResult(1, '', 'compose file "/path/docker-compose.yml" is invalid: no such file or directory'),
        ];

        expect(fn () => $this->launcher->assertNotRunning($server, $project))
            ->toThrow(function (RuntimeException $e): void {
                expect($e->getMessage())->toStartWith('project stratum-1-test-project:');
                expect($e->getMessage())->toContain('compose file "/path/docker-compose.yml" is invalid: no such file or directory');
                expect($e->getMessage())->not->toContain('already has running containers');
            });
    });
});

describe('ComposeStackLauncher::pull', function (): void {
    it('issues pull as detached helper container, polls to completion, removes container on success', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollOptions = PollOptions::simple(config('deploy.up_timeout_seconds'), config('deploy.db_poll_interval_ms'));
        $containerNamePrefix = 'stratum-deploy-pull-test-project-';
        $capturedCommand = null;

        // The probe's runAndPoll returns a success result
        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 0,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 0, 'health' => null]
        );

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) use ($containerNamePrefix) {
                    return str_starts_with($name, $containerNamePrefix);
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) use ($containerNamePrefix) {
                return str_starts_with($name, $containerNamePrefix);
            }));

        $this->launcher->pull($server, $project);

        // Assert the command that was passed to runAndPoll
        expect($capturedCommand)->not->toBeNull();
        expect($capturedCommand)->toContain("docker run -d --name 'stratum-deploy-pull-test-project-");
        expect($capturedCommand)->toContain('--label com.stratum.managed=deploy');
        expect($capturedCommand)->toContain('docker compose');
        expect($capturedCommand)->toContain(' pull');
        expect($capturedCommand)->toContain(config('deploy.compose_helper_image'));
        expect($capturedCommand)->not->toContain('up -d');
    });

    it('throws RuntimeException with scrubbed log tail on pull failure', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 1,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 1, 'health' => null]
        );

        $capturedCommand = null;

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) {
                    return str_starts_with($name, 'stratum-deploy-pull-test-project-');
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        // Executor returns logs for the failed container (with -e pattern that CommandRedactor handles)
        $this->executor->responses = [
            new CommandResult(0, "error line 1\nerror line 2\n-e PASSWORD=secret", ''),
        ];

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-pull-test-project-');
            }));

        expect(fn () => $this->launcher->pull($server, $project))
            ->toThrow(RuntimeException::class, 'image pull failed for project test-project');

        // Verify docker logs was called with correct tail
        $logsCall = collect($this->executor->executed)
            ->first(fn ($call) => str_contains($call['command'], 'docker logs --tail'));

        expect($logsCall)->not->toBeNull();
        expect($logsCall['command'])->toContain('docker logs --tail 200');
        expect($logsCall['command'])->toContain('2>&1');

        // lastLogTail should return the scrubbed tail
        expect($this->launcher->lastLogTail())
            ->not->toContain('secret')
            ->toContain('***')
            ->toContain('error line 1')
            ->toContain('error line 2');
    });

    it('handles launch failure in runAndPoll', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: -1,
            health_status: 'launch_failed',
            state: ['running' => false, 'exit_code' => -1, 'health' => null],
            launch_error: 'docker: Error response from daemon: pull access denied'
        );

        $capturedCommand = null;

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) {
                    return str_starts_with($name, 'stratum-deploy-pull-test-project-');
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        // For launch_failed, captureFailureLogs uses launch_error, not docker logs
        // So no executor response needed for docker logs

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-pull-test-project-');
            }));

        expect(fn () => $this->launcher->pull($server, $project))
            ->toThrow(RuntimeException::class, 'image pull failed for project test-project');

        // lastLogTail should contain the launch_error (redacted if needed)
        expect($this->launcher->lastLogTail())->toContain('pull access denied');
    });
});

describe('ComposeStackLauncher::up', function (): void {
    it('issues up -d as detached helper container, polls to completion, removes container on success', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 0,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 0, 'health' => null]
        );

        $capturedCommand = null;

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) {
                    return str_starts_with($name, 'stratum-deploy-up-test-project-');
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-up-test-project-');
            }));

        $this->launcher->up($server, $project);

        // Assert the command that was passed to runAndPoll
        expect($capturedCommand)->not->toBeNull();
        expect($capturedCommand)->toContain("docker run -d --name 'stratum-deploy-up-test-project-");
        expect($capturedCommand)->toContain('--label com.stratum.managed=deploy');
        expect($capturedCommand)->toContain('docker compose');
        expect($capturedCommand)->toContain(' up -d');
        expect($capturedCommand)->toContain(config('deploy.compose_helper_image'));
        expect($capturedCommand)->not->toContain(' pull');
    });

    it('throws RuntimeException with scrubbed log tail on up failure and runs down best-effort', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 1,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 1, 'health' => null]
        );

        $capturedCommand = null;

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) {
                    return str_starts_with($name, 'stratum-deploy-up-test-project-');
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        // Executor returns logs for the failed container (with -e pattern that CommandRedactor handles)
        $this->executor->responses = [
            new CommandResult(0, "service web failed to start\n-e PASSWORD=supersecret", ''), // docker logs
            new CommandResult(1, '', 'down failed'), // down command (non-zero swallowed)
        ];

        // down() should be called best-effort (non-detached, no -v)
        $downCmd = $this->compose->build($project, 'down');

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-up-test-project-');
            }));

        expect(fn () => $this->launcher->up($server, $project))
            ->toThrow(RuntimeException::class, 'compose up failed for project test-project');

        // Verify docker logs was called
        $logsCall = collect($this->executor->executed)
            ->first(fn ($call) => str_contains($call['command'], 'docker logs --tail'));

        expect($logsCall)->not->toBeNull();
        expect($logsCall['command'])->toContain('docker logs --tail 200');
        expect($logsCall['command'])->toContain('2>&1');

        // Verify down was called
        $downCall = collect($this->executor->executed)
            ->first(fn ($call) => $call['command'] === $downCmd);

        expect($downCall)->not->toBeNull();
        expect($downCall['timeout'])->toBe(300);

        expect($this->launcher->lastLogTail())
            ->not->toContain('supersecret')
            ->toContain('***')
            ->toContain('service web failed to start');
    });

    it('handles launch failure in runAndPoll for up', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: -1,
            health_status: 'launch_failed',
            state: ['running' => false, 'exit_code' => -1, 'health' => null],
            launch_error: 'docker: Error response from daemon: conflict'
        );

        $capturedCommand = null;

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(
                Mockery::type(Server::class),
                Mockery::on(function ($name) {
                    return str_starts_with($name, 'stratum-deploy-up-test-project-');
                }),
                Mockery::on(function ($cmd) use (&$capturedCommand) {
                    $capturedCommand = $cmd;

                    return true;
                }),
                Mockery::type(PollOptions::class)
            )
            ->andReturn($pollResult);

        // For launch_failed, captureFailureLogs uses launch_error, not docker logs
        // But down() is still called
        $downCmd = $this->compose->build($project, 'down');
        $this->executor->responses = [
            new CommandResult(0, '', ''), // down command
        ];

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-up-test-project-');
            }));

        expect(fn () => $this->launcher->up($server, $project))
            ->toThrow(
                function (RuntimeException $e): void {
                    expect($e->getMessage())->toContain('compose up failed for project test-project');
                },
                'compose up failed for project test-project'
            );

        // lastLogTail should contain the launch_error (redacted if needed)
        expect($this->launcher->lastLogTail())->toContain('conflict');
    });
});

describe('ComposeStackLauncher::down', function (): void {
    it('runs down non-detached with 300s timeout, swallows non-zero exit', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $downCmd = $this->compose->build($project, 'down');
        $this->executor->responses = [
            new CommandResult(1, '', 'some error'), // non-zero exit
        ];

        // Should not throw
        $this->launcher->down($server, $project);

        expect($this->executor->executed)->toHaveCount(1);
        expect($this->executor->executed[0]['command'])->toBe($downCmd);
        expect($this->executor->executed[0]['timeout'])->toBe(300);
    });

    it('runs down non-detached with 300s timeout, succeeds on zero exit', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject();

        $downCmd = $this->compose->build($project, 'down');
        $this->executor->responses = [
            new CommandResult(0, '', ''),
        ];

        $this->launcher->down($server, $project);

        expect($this->executor->executed)->toHaveCount(1);
        expect($this->executor->executed[0]['command'])->toBe($downCmd);
        expect($this->executor->executed[0]['timeout'])->toBe(300);
    });
});

describe('ComposeStackLauncher::lastLogTail', function (): void {
    it('returns empty string when nothing has failed yet', function (): void {
        expect($this->launcher->lastLogTail())->toBe('');
    });

    it('returns bounded tail from most recent pull failure', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 1,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 1, 'health' => null]
        );

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::type('string'), Mockery::type('string'), Mockery::type(PollOptions::class))
            ->andReturn($pollResult);

        $longOutput = str_repeat("line\n", 300); // More than 200 lines
        $this->executor->responses = [
            new CommandResult(0, $longOutput, ''),
        ];

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once();

        expect(fn () => $this->launcher->pull($server, $project))
            ->toThrow(RuntimeException::class);

        $tail = $this->launcher->lastLogTail();
        expect($tail)->not->toBe('');

        $lines = explode("\n", trim($tail));
        expect(count($lines))->toBeLessThanOrEqual(200);
    });

    it('returns bounded tail from most recent up failure (overwrites pull tail)', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        // First, a pull failure
        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 1,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 1, 'health' => null]
        );

        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::type('string'), Mockery::type('string'), Mockery::type(PollOptions::class))
            ->andReturn($pollResult);

        $this->executor->responses = [
            new CommandResult(0, 'pull error', ''),
        ];

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once();

        try {
            $this->launcher->pull($server, $project);
        } catch (RuntimeException) {
        }

        expect($this->launcher->lastLogTail())->toContain('pull error');

        // Then, an up failure should overwrite the tail
        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::type('string'), Mockery::type('string'), Mockery::type(PollOptions::class))
            ->andReturn($pollResult);

        $downCmd = $this->compose->build($project, 'down');
        $this->executor->responses = [
            new CommandResult(0, 'up error', ''), // docker logs
            new CommandResult(0, '', ''), // down
        ];

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once();

        try {
            $this->launcher->up($server, $project);
        } catch (RuntimeException) {
        }

        expect($this->launcher->lastLogTail())->toContain('up error');
    });
});

describe('ComposeStackLauncher integration: pull and up both work', function (): void {
    it('issues pull and up as detached helper containers', function (): void {
        $server = mockServerForLauncher();
        $project = buildLauncherProject(['slug' => 'test-project']);

        $pollResult = new ContainerPollResult(
            timed_out: false,
            exit_code: 0,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 0, 'health' => null]
        );

        // Pull phase
        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-pull-test-project-');
            }), Mockery::type('string'), Mockery::type(PollOptions::class))
            ->andReturn($pollResult);

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-pull-test-project-');
            }));

        // Up phase
        $this->probe
            ->shouldReceive('runAndPoll')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-up-test-project-');
            }), Mockery::type('string'), Mockery::type(PollOptions::class))
            ->andReturn($pollResult);

        $this->probe
            ->shouldReceive('cleanupContainer')
            ->once()
            ->with(Mockery::type(Server::class), Mockery::on(function ($name) {
                return str_starts_with($name, 'stratum-deploy-up-test-project-');
            }));

        $this->launcher->pull($server, $project);
        $this->launcher->up($server, $project);
    });
});
