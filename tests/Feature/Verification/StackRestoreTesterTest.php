<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestFailureClass;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\RestoreTestStageException;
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
        ->twice()
        ->andReturn($pollResult);

    $probe
        ->shouldReceive('cleanupContainer')
        ->twice();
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
        ->and($result['failure_class'])->toBeNull();

    expect(downCalls($executor->executed))->toBe(1);
});

it('returns FAILED with StackReadiness for an unhealthy service', function (): void {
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
        ->and($result['error'])->toContain('web');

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
        ->and($result['error'])->toContain('web');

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
        ->and($result['error'])->toContain('web');

    expect(downCalls($executor->executed))->toBe(1);
});

it('throws ImagePrepare and tears down even when pull fails', function (): void {
    [$executor, , $probe, , $tester] = makeTester();
    $server = stackTesterServer();
    $project = stackTesterProject();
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

    $successPoll = new ContainerPollResult(
        timed_out: false,
        exit_code: 0,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 0, 'health' => null],
    );
    $failedPoll = new ContainerPollResult(
        timed_out: false,
        exit_code: 1,
        health_status: 'exited',
        state: ['running' => false, 'exit_code' => 1, 'health' => null],
    );

    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($successPoll);
    $probe
        ->shouldReceive('runAndPoll')
        ->once()
        ->andReturn($failedPoll);

    $probe
        ->shouldReceive('cleanupContainer')
        ->twice();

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
