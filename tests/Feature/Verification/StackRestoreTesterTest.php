<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestFailureClass;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\BuiltImageFidelityException;
use App\Exceptions\RestoreTestStageException;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\Server;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\RemoteContainerProbe;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\StackRestoreTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

class StackRestoreTesterRecordingExecutor implements ServerExecutor
{
    /** @var array<int, array{server: Server, command: string, timeout: ?int, result: CommandResult}> */
    public array $executed = [];

    /** @var list<CommandResult> */
    public array $responses = [];

    /** @var list<CommandResult> */
    public array $logResponses = [];

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        // Handle docker compose logs commands for log capture
        if (str_contains($command, 'logs --tail 200')) {
            $response = array_shift($this->logResponses) ?? new CommandResult(0, '', '');
            $this->executed[] = [
                'server' => $server,
                'command' => $command,
                'timeout' => $timeoutSeconds,
                'result' => $response,
            ];

            return $response;
        }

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
    Config::set('restore.stack_up_timeout_seconds', 300);
    Config::set('verification.poll_interval_ms', 10);
});

afterEach(function (): void {
    Mockery::close();
});

function stackTesterServer(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

function stackTesterSubject(string $service = 'web'): RestoreTestSubject
{
    return new RestoreTestSubject(
        kind: RestoreTestSubjectKind::Stack,
        key: 'myapp'."\0".'/srv/myapp',
        displayName: 'myapp',
        applications: collect([
            Application::factory()->make(['compose_service' => $service]),
        ]),
        size: 1024,
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: ?array{destination: string}, volumes: list<mixed>, databases: list<mixed>, verification: bool}
 */
function stackTesterProject(array $overrides = []): array
{
    /** @var array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: ?array{destination: string}, volumes: list<mixed>, databases: list<mixed>, verification: bool} $project */
    $project = array_merge([
        'slug' => 'stratum-verify-1-1-myapp',
        'deploy_path' => '/mnt/restore/run/verification',
        'compose_dir' => '/mnt/restore/run/verification/compose',
        'files' => [
            ['destination' => '/mnt/restore/run/verification/compose/docker-compose.yml'],
        ],
        'env' => null,
        'volumes' => [],
        'databases' => [],
        'verification' => true,
    ], $overrides);

    return $project;
}

/**
 * @return array{0: StackRestoreTesterRecordingExecutor, 1: ComposeCommandBuilder, 2: MockInterface&RemoteContainerProbe, 3: ComposeStackLauncher, 4: StackRestoreTester}
 */
function makeTester(): array
{
    $executor = new StackRestoreTesterRecordingExecutor;
    $compose = new ComposeCommandBuilder;
    /** @var MockInterface&RemoteContainerProbe $probe */
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $launcher = new ComposeStackLauncher($executor, $compose, $probe);
    $tester = new StackRestoreTester($executor, $compose, $launcher);

    return [$executor, $compose, $probe, $launcher, $tester];
}

/**
 * @param  MockInterface&RemoteContainerProbe  $probe
 */
function mockPullAndUp(MockInterface $probe): void
{
    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 0,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 0, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($pollResult);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();
}

/**
 * @param  array<int, array{server: Server, command: string, timeout: ?int, result: CommandResult}>  $executed
 */
function downCalls(array $executed): int
{
    $count = 0;
    foreach ($executed as $call) {
        if (str_contains($call['command'], 'down -v --remove-orphans')) {
            $count++;
        }
    }

    return $count;
}

it('returns PASSED for a healthy stack with per-service health and RTO', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
        ['Service' => 'db', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED)
        ->and($result['health_check'])->toBe('healthy')
        ->and($result['rto_seconds'])->toBeInt()
        ->and($result['services'])->toHaveKey('web')
        ->and($result['services']['web']['health'])->toBe('healthy')
        ->and($result['services']['web']['state'])->toBe('running')
        ->and($result['error'])->toBeNull()
        ->and($result['failure_class'])->toBeNull()
        ->and($result['failing_service'])->toBeNull();

    expect(downCalls($executor->executed))->toBe(1);
});

it('returns FAILED with StackReadiness for an unhealthy service', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($result['error'])->toContain('web')
        ->and($result['failing_service'])->toBe('web');

    expect(downCalls($executor->executed))->toBe(1);
});

it('returns FAILED with ServiceExited for a non-zero exit', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'exited', 'Health' => null, 'ExitCode' => 1],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($result['error'])->toContain('web')
        ->and($result['failing_service'])->toBe('web');

    expect(downCalls($executor->executed))->toBe(1);
});

it('returns FAILED with StackReadiness on timeout', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'starting', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($result['error'])->toContain('web')
        ->and($result['failing_service'])->toBe('web');

    expect(downCalls($executor->executed))->toBe(1);
});

it('records OfflineBoot when captured service logs carry the boot-time install signature', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'starting', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    $executor->logResponses = [
        new CommandResult(0, "Skipped tesseract-ocr-ara: Package not found!\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::OfflineBoot)
        ->and($result['error'])->toContain('web')
        ->and($result['error'])->toContain('Package not found');

    expect(downCalls($executor->executed))->toBe(1);
});

it('throws ImagePrepare and tears down even when pull fails', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
        ],
    ]);
    $subject = stackTesterSubject();

    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($pollResult);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $executor->responses = [
        new CommandResult(1, '', 'No such image'),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ImagePrepare);

    expect(downCalls($executor->executed))->toBe(1);
});

it('throws ComposeUp and tears down when compose up fails', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    $failedPoll = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($failedPoll);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ComposeUp);

    expect(downCalls($executor->executed))->toBe(1);
});

it('includes docker-compose.override.yml in ps command for verification project with empty volumes/databases', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject(['volumes' => [], 'databases' => [], 'verification' => true]);
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];

    $tester->run($server, $project, $subject);

    $psCommand = null;
    foreach ($executor->executed as $call) {
        if (str_contains($call['command'], 'ps --format json')) {
            $psCommand = $call['command'];
            break;
        }
    }
    expect($psCommand)->not->toBeNull();
    expect((string) $psCommand)->toContain('docker-compose.override.yml');
});

it('appends captured service logs to error for unhealthy service', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    // Provide log response for the failing service
    $executor->logResponses = [
        new CommandResult(0, "ERROR: connection refused\n  at /app/src/Server.php:42\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($result['error'])->toContain('web')
        ->and($result['error'])->toContain('--- Service logs')
        ->and($result['error'])->toContain('connection refused');

    // Verify logs command was executed
    $logsCommands = array_filter($executor->executed, fn ($c) => str_contains($c['command'], 'logs --tail 200'));
    expect($logsCommands)->toHaveCount(1);
});

it('appends captured service logs to error for exited service', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'exited', 'Health' => null, 'ExitCode' => 1],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    $executor->logResponses = [
        new CommandResult(0, "panic: runtime error\n  at main.go:10\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($result['error'])->toContain('web')
        ->and($result['error'])->toContain('--- Service logs')
        ->and($result['error'])->toContain('panic: runtime error');

    $logsCommands = array_filter($executor->executed, fn ($c) => str_contains($c['command'], 'logs --tail 200'));
    expect($logsCommands)->toHaveCount(1);
});

it('appends captured service logs to error on timeout', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'starting', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    $executor->logResponses = [
        new CommandResult(0, "waiting for database...\n  retrying in 5s\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($result['error'])->toContain('web')
        ->and($result['error'])->toContain('--- Service logs')
        ->and($result['error'])->toContain('waiting for database');

    $logsCommands = array_filter($executor->executed, fn ($c) => str_contains($c['command'], 'logs --tail 200'));
    expect($logsCommands)->toHaveCount(1);
});

it('captures logs for multiple failing services', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject('web'); // web service
    // Add a second service to the subject
    $subject = new RestoreTestSubject(
        kind: RestoreTestSubjectKind::Stack,
        key: 'myapp'."\0".'/srv/myapp',
        displayName: 'myapp',
        applications: collect([
            Application::factory()->make(['compose_service' => 'web']),
            Application::factory()->make(['compose_service' => 'db']),
        ]),
        size: 1024,
    );

    mockPullAndUp($probe);

    // Both services unhealthy
    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
        ['Service' => 'db', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    // Log responses for both services (in order they're captured)
    $executor->logResponses = [
        new CommandResult(0, "web error log\n", ''),
        new CommandResult(0, "db error log\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['error'])->toContain('--- Service logs')
        ->and($result['error'])->toContain('web error log')
        ->and($result['error'])->toContain('db error log')
        ->and($result['error'])->toContain('=== Service: web ===')
        ->and($result['error'])->toContain('=== Service: db ===');

    $logsCommands = array_filter($executor->executed, fn ($c) => str_contains($c['command'], 'logs --tail 200'));
    expect($logsCommands)->toHaveCount(2);
});

it('redacts secrets in captured service logs', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 0);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $psJson, ''),
    ];
    // Log output with secrets
    $executor->logResponses = [
        new CommandResult(0, "PASSWORD=secret123\nDATABASE_URL=postgres://user:pass@db:5432/app\n", ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['error'])->not->toContain('secret123')
        ->and($result['error'])->not->toContain('pass@db')
        ->and($result['error'])->toContain('PASSWORD=***')
        ->and($result['error'])->toContain('postgres://***:***@db:5432/app');
});

it('passes when a service is unhealthy for early polls then healthy before the deadline', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $unhealthyJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $healthyJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, $unhealthyJson, ''),
        new CommandResult(0, $healthyJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED)
        ->and($result['health_check'])->toBe('healthy')
        ->and($result['error'])->toBeNull();
});

it('returns FAILED with unhealthy when a service is unhealthy until the deadline', function (): void {
    Config::set('restore.stack_up_timeout_seconds', 1);
    Config::set('verification.poll_interval_ms', 10);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'unhealthy', 'ExitCode' => 0],
    ]);
    $executor->responses = array_fill(0, 1000, new CommandResult(0, $psJson, ''));

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($result['health_check'])->toBe('unhealthy')
        ->and($result['error'])->toContain('service web is unhealthy')
        ->and($result['failing_service'])->toBe('web');

    $psPolls = array_values(array_filter($executor->executed, fn ($c) => str_contains($c['command'], 'ps --format json')));
    expect(count($psPolls))->toBeGreaterThan(1);

    expect(downCalls($executor->executed))->toBe(1);
});

it('includes launcher log tail in ImagePrepare exception when non-empty', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
        ],
    ]);
    $subject = stackTesterSubject();

    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($pollResult);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $executor->responses = [
        new CommandResult(1, '', 'No such image'),
    ];
    $executor->logResponses = [
        new CommandResult(0, "pull failure tail line\n", ''),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ImagePrepare)
        ->and($exception->getMessage())->toContain('image pull failed for project')
        ->and($exception->getMessage())->toContain('pull failure tail line');
});

it('keeps generic message in ImagePrepare exception when launcher tail is empty', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
        ],
    ]);
    $subject = stackTesterSubject();

    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($pollResult);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $executor->responses = [
        new CommandResult(1, '', 'No such image'),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ImagePrepare)
        ->and($exception->getMessage())->toContain('image pull failed for project');
});

it('includes launcher log tail in ComposeUp exception when non-empty', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    $failedPoll = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($failedPoll);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $executor->logResponses = [
        new CommandResult(0, "up failure tail line\n", ''),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ComposeUp)
        ->and($exception->getMessage())->toContain('compose up failed for project')
        ->and($exception->getMessage())->toContain('up failure tail line');
});

it('keeps generic message in ComposeUp exception when launcher tail is empty', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    $failedPoll = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($failedPoll);

    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (RestoreTestStageException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(RestoreTestStageException::class)
        ->and($exception->failureClass)->toBe(RestoreTestFailureClass::ComposeUp)
        ->and($exception->getMessage())->toContain('compose up failed for project');
});

it('skips pull when every service image exists locally', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
            ['name' => 'db', 'image' => 'postgres:15@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'],
        ],
    ]);
    $subject = stackTesterSubject();

    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 0,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 0, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($pollResult);
    $probe
        ->shouldReceive('cleanupContainer')
        ->once();

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, '[]', ''),
        new CommandResult(0, '[]', ''),
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED);

    $pullCommands = array_values(array_filter($executor->executed, fn ($c) => str_contains($c['command'], ' pull')));
    expect($pullCommands)->toBeEmpty();
});

it('pulls only the missing service image', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'nginx:latest@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
            ['name' => 'db', 'image' => 'postgres:15@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'],
        ],
    ]);
    $subject = stackTesterSubject();

    $pollResult = new ContainerPollResult(
        timed_out: false,
        exit_code: 0,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 0, 'health' => null],
    );

    $captured = [];
    $probe
        ->shouldReceive('runAndPoll')
        ->twice()
        ->with(
            Mockery::any(),
            Mockery::any(),
            Mockery::on(function ($cmd) use (&$captured) {
                $captured[] = $cmd;

                return true;
            }),
            Mockery::any()
        )
        ->andReturn($pollResult);
    $probe
        ->shouldReceive('cleanupContainer')
        ->twice();

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, '[]', ''),
        new CommandResult(1, '', 'No such image'),
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED);

    expect($captured)->toHaveCount(2);
    expect($captured[0])->toContain(' pull db');
    expect($captured[0])->not->toContain(' pull web');
});

it('runs when a built image exists and its id matches the manifest image_id', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $imageId = 'sha256:'.str_repeat('a', 64);
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'myapp-web:latest', 'image_id' => $imageId],
        ],
    ]);
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);
    $executor->responses = [
        new CommandResult(0, '', ''),
        new CommandResult(0, $imageId."\n", ''),
        new CommandResult(0, $psJson, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED);
});

it('throws BuiltImageFidelityException when a built image id differs', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $backupId = 'sha256:'.str_repeat('a', 64);
    $hostId = 'sha256:'.str_repeat('b', 64);
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'myapp-web:latest', 'image_id' => $backupId],
        ],
    ]);
    $subject = stackTesterSubject();

    $executor->responses = [
        new CommandResult(0, '', ''),
        new CommandResult(0, $hostId."\n", ''),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (BuiltImageFidelityException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(BuiltImageFidelityException::class)
        ->and($exception->getMessage())->toContain('no longer matches this backup')
        ->and($exception->getMessage())->toContain($backupId);

    expect(downCalls($executor->executed))->toBe(1);

    $upCommands = array_values(array_filter($executor->executed, fn ($c) => str_contains($c['command'], ' up')));
    expect($upCommands)->toBeEmpty();
});

it('throws BuiltImageFidelityException when a built image is missing', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $backupId = 'sha256:'.str_repeat('a', 64);
    $project = stackTesterProject([
        'services' => [
            ['name' => 'web', 'image' => 'myapp-web:latest', 'image_id' => $backupId],
        ],
    ]);
    $subject = stackTesterSubject();

    $executor->responses = [
        new CommandResult(1, '', 'No such image'),
    ];

    $exception = null;
    try {
        $tester->run($server, $project, $subject);
    } catch (BuiltImageFidelityException $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(BuiltImageFidelityException::class)
        ->and($exception->getMessage())->toContain('no longer matches this backup')
        ->and($exception->getMessage())->toContain($backupId);

    expect(downCalls($executor->executed))->toBe(1);

    $upCommands = array_values(array_filter($executor->executed, fn ($c) => str_contains($c['command'], ' up')));
    expect($upCommands)->toBeEmpty();
});

it('passes when a transient TimeoutException occurs mid ps-loop then succeeds', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject();

    mockPullAndUp($probe);

    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => 'healthy', 'ExitCode' => 0],
    ]);

    $psCallCount = 0;
    $mockExecutor = Mockery::mock(ServerExecutor::class);
    $mockExecutor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeout = null) use (&$psCallCount, $psJson): CommandResult {
            if (str_contains($command, 'logs --tail 200')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($command, 'down -v --remove-orphans')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($command, 'ps --format json')) {
                $psCallCount++;
                if ($psCallCount === 1) {
                    throw new TimeoutException('SSH command timed out: docker compose ps');
                }

                return new CommandResult(0, $psJson, '');
            }

            return new CommandResult(0, '', '');
        });
    $mockExecutor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $compose = new ComposeCommandBuilder;
    $launcher = new ComposeStackLauncher($mockExecutor, $compose, $probe);
    $tester2 = new StackRestoreTester($mockExecutor, $compose, $launcher);

    $result = $tester2->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED)
        ->and($psCallCount)->toBe(2);
});

it('a healthcheck-less app service that exits during the soak records the failure instead of passing', function (): void {
    Config::set('restore.scratch_soak_seconds', 2);
    Config::set('verification.poll_interval_ms', 10);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject('web');

    mockPullAndUp($probe);

    // First poll: service is running, no healthcheck (health = null)
    $psJson1 = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => null, 'ExitCode' => 0],
    ]);
    // Second poll: service has exited with non-zero code
    $psJson2 = (string) json_encode([
        ['Service' => 'web', 'State' => 'exited', 'Health' => null, 'ExitCode' => 1],
    ]);

    $executor->responses = [
        new CommandResult(0, $psJson1, ''),
        new CommandResult(0, $psJson2, ''),
    ];

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::FAILED)
        ->and($result['failure_class'])->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($result['error'])->toContain('web')
        ->and($result['failing_service'])->toBe('web');

    expect(downCalls($executor->executed))->toBe(1);
});

it('a healthcheck-less app service that holds running through the soak passes', function (): void {
    Config::set('restore.scratch_soak_seconds', 1);
    Config::set('verification.poll_interval_ms', 10);

    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
    $subject = stackTesterSubject('web');

    mockPullAndUp($probe);

    // Service stays running with no healthcheck throughout the soak
    $psJson = (string) json_encode([
        ['Service' => 'web', 'State' => 'running', 'Health' => null, 'ExitCode' => 0],
    ]);

    // Provide enough responses for the soak window (soak=1s, interval=10ms -> ~100 polls)
    $executor->responses = array_fill(0, 150, new CommandResult(0, $psJson, ''));

    $result = $tester->run($server, $project, $subject);

    expect($result['status'])->toBe(VerificationRunStatus::PASSED)
        ->and($result['health_check'])->toBe('healthy')
        ->and($result['error'])->toBeNull()
        ->and($result['services']['web']['health'])->toBeNull()
        ->and($result['services']['web']['state'])->toBe('running');

    expect(downCalls($executor->executed))->toBe(1);
});

it('the soak default is 120', function (): void {
    expect(config('restore.scratch_soak_seconds'))->toBe(120);
});
