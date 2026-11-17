<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\RestoreTestFailureClass;
use App\Exceptions\TimeoutException;
use App\Models\Backup;
use App\Models\Server;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use Carbon\Carbon;

/**
 * Contract tests for App\Services\RemoteContainerProbe (AUD-04-05).
 *
 * The per-domain suites (DatabaseDumpEngineTest, ResticWrapperTest,
 * RestoreTestRunnerTest) prove each consumer end to end. This file pins the
 * SHARED seam those consumers delegate to: the poll loop, the timeout budget,
 * the ResticJsonParser state decode, the health-check arms, and the
 * `docker rm -f` cleanup idiom.
 */
beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'backup.max_run_seconds' => 7200,
        'verification.poll_interval_ms' => 10,
        'verification.health_check_timeout_seconds' => 300,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Build a canned ServerExecutor that returns a fixed sequence of
 * `docker inspect` responses for a given container name.
 *
 * @param  array{inspect_sequence?: list<string>, launch_result?: CommandResult, health_timeout?: bool, launch_timeout?: bool}  $overrides
 */
function cannedRemoteContainerProbeExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): ServerExecutor {
    $inspectSequence = $overrides['inspect_sequence'] ?? [
        '{"Running":true,"ExitCode":0}',
        '{"Running":false,"ExitCode":0}',
    ];
    $launchResult = $overrides['launch_result'] ?? new CommandResult(0, 'container-id');
    $healthTimeout = $overrides['health_timeout'] ?? false;
    $launchTimeout = $overrides['launch_timeout'] ?? false;

    // Image preflight defaults: present, pull succeeds.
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

    $inspectIndex = 0;
    $launchCalled = false;

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeoutSeconds = null) use (&$executed, &$inspectSequence, &$inspectIndex, $launchResult, &$launchCalled, $healthTimeout, $launchTimeout, $imageMissing, $pullFailed, $pullError): CommandResult {
            $executed[] = $command;

            // Pre-cleanup: docker rm -f
            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            // Image inspect preflight
            if (str_contains($command, 'docker image inspect')) {
                if ($imageMissing) {
                    return new CommandResult(1, '', 'No such image: ...');
                }

                return new CommandResult(0, '[]');
            }

            // Image pull preflight
            if (str_contains($command, 'docker pull')) {
                if ($pullFailed) {
                    return new CommandResult(1, '', $pullError);
                }

                return new CommandResult(0, 'pulled');
            }

            // Launch: docker run -d
            if (str_contains($command, 'docker run -d')) {
                $launchCalled = true;

                if ($launchTimeout) {
                    throw new TimeoutException('SSH command timed out: docker run -d --name test-container alpine sleep 1');
                }

                return $launchResult;
            }

            // Poll: docker inspect --format '{{json .State}}'
            if (str_contains($command, 'docker inspect --format') && str_contains($command, '{{json .State}}')) {
                if ($healthTimeout) {
                    // Always running, no health check → outer timeout
                    return new CommandResult(0, '{"Running":true}');
                }

                if (isset($inspectSequence[$inspectIndex])) {
                    $result = $inspectSequence[$inspectIndex];
                    $inspectIndex++;

                    return new CommandResult(0, $result);
                }

                // Default: exited cleanly
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            // docker logs
            if (str_contains($command, 'docker logs')) {
                return new CommandResult(0, 'container logs output');
            }

            // docker kill on timeout
            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

it('resolves healthy when container has Health.Status=healthy', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"Health":{"Status":"healthy"}}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::forHealthCheck());

    expect($result->isHealthy())->toBeTrue()
        ->and($result->health_status)->toBe('healthy')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(0)
        ->and($result->oom_killed)->toBeFalse();

    // Probe issues rm -f cleanup (pre-cleanup + post-cleanup is caller's responsibility)
    // The probe itself does pre-cleanup in runAndPoll, and caller does post-cleanup in finally
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(1); // pre-cleanup only (post-cleanup is caller's job)

    // Should not have polled again after healthy
    $inspectCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '{{json .State}}'));
    expect($inspectCmds)->toHaveCount(1);
});

it('carries oom_killed flag on exited result', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":false,"ExitCode":137,"OOMKilled":true}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple());

    expect($result->oom_killed)->toBeTrue();
});

it('resolves unhealthy when container has Health.Status=unhealthy', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"Health":{"Status":"unhealthy"}}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::forHealthCheck());

    expect($result->isHealthy())->toBeFalse()
        ->and($result->health_status)->toBe('unhealthy')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(1)
        ->and($result->oom_killed)->toBeFalse();
});

it('resolves exited with exit code 0 when container exits cleanly without health check', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"ExitCode":0}',
            '{"Running":false,"ExitCode":0}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple());

    expect($result->isSuccess())->toBeTrue()
        ->and($result->health_status)->toBe('exited')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(0);
});

it('resolves exited with non-zero exit code when container fails without health check', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"ExitCode":0}',
            '{"Running":false,"ExitCode":1}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine false', PollOptions::simple());

    expect($result->isSuccess())->toBeFalse()
        ->and($result->health_status)->toBe('exited')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(1);
});

it('returns timed_out result (not exception) when budget expires', function (): void {
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'health_timeout' => true,
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 100', PollOptions::simple(1));

    expect($result->timed_out)->toBeTrue()
        ->and($result->health_status)->toBe('timeout')
        ->and($result->exit_code)->toBe(-1)
        ->and($result->oom_killed)->toBeFalse();

    // Probe should have issued docker kill on timeout
    $killCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker kill') && str_contains($c, 'test-container'));
    expect($killCmds)->toHaveCount(1);

    // Probe should have issued pre-cleanup rm -f
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(1);
});

it('issues pre-cleanup docker rm -f before launch', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"ExitCode":0}',
            '{"Running":false,"ExitCode":0}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple());

    // First command should be pre-cleanup rm -f
    $firstCmd = $executed[0];
    expect($firstCmd)->toContain('docker rm -f test-container');
});

it('issues launch_failed result when docker run fails', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'launch_result' => new CommandResult(1, '', 'container name already in use'),
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple());

    expect($result->health_status)->toBe('launch_failed')
        ->and($result->launch_error)->toContain('container name already in use')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->oom_killed)->toBeFalse();

    // Probe should have issued cleanup on launch failure too
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(2); // pre-cleanup + cleanup on launch failure
});

it('cleanupContainer issues the exact docker rm -f idiom', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            return new CommandResult(0, '');
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $probe->cleanupContainer($server, 'my-container');

    expect($executed)->toHaveCount(1)
        ->and($executed[0])->toBe('docker rm -f my-container 2>/dev/null || true');
});

it('handles malformed json from docker inspect gracefully', function (): void {
    config(['backup.poll_interval_ms' => 250]);
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => array_fill(0, 10, 'not json at all'),
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(1));

    // Malformed JSON -> indeterminate -> retries; ends timed out
    expect($result->timed_out)->toBeTrue()
        ->and($result->health_status)->toBe('timeout');

    // Retries within the budget before giving up.
    $inspectCount = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '{{json .State}}'))->count();
    expect($inspectCount)->toBeGreaterThanOrEqual(2);

    // No container cleanup beyond the pre-launch rm -f: unknown state never destroys.
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(1); // pre-cleanup only

    // Unknown state never issues docker kill.
    $killCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker kill'));
    expect($killCmds)->toHaveCount(0);
});

it('instant-exit container returns on first inspect without initial usleep', function (): void {
    config(['backup.poll_interval_ms' => 2000]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    // Container exits instantly - only one inspect response with Running=false
    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":false,"ExitCode":0}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $start = microtime(true);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine true', PollOptions::simple());
    $elapsedMs = (microtime(true) - $start) * 1000;

    expect($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(0)
        ->and($elapsedMs)->toBeLessThan(900); // Old behavior: >=2000ms due to initial usleep

    $inspectCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '{{json .State}}'));
    expect($inspectCmds)->toHaveCount(1);
});

it('treats a failed docker inspect as indeterminate: retries and ends timed out without cleanup', function (): void {
    config(['backup.poll_interval_ms' => 250]);
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $callCount = 0;
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$callCount): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                $callCount++;

                return new CommandResult(1, '', 'docker daemon not responding');
            }

            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $start = microtime(true);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(1));
    $elapsedMs = (microtime(true) - $start) * 1000;

    expect($result->timed_out)->toBeTrue()
        ->and($result->health_status)->toBe('timeout')
        ->and($callCount)->toBeGreaterThanOrEqual(2)
        ->and($elapsedMs)->toBeGreaterThanOrEqual(250);

    // No container cleanup beyond the pre-launch rm -f: unknown state never destroys.
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(1); // pre-cleanup only
});

it('treats an empty docker inspect as indeterminate: retries and ends timed out without cleanup', function (): void {
    config(['backup.poll_interval_ms' => 250]);
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $callCount = 0;
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$callCount): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                $callCount++;

                return new CommandResult(0, ''); // empty output
            }

            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->pollExisting($server, 'test-container', 'container-id', PollOptions::simple(1));

    expect($result->timed_out)->toBeTrue()
        ->and($result->health_status)->toBe('timeout')
        ->and($callCount)->toBeGreaterThanOrEqual(2);

    // pollExisting performs no cleanup at all — unknown state never destroys.
    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f'));
    expect($rmCmds)->toHaveCount(0);
});

it('treats unparseable (non-JSON) docker inspect output as indeterminate: retries and ends timed out without cleanup', function (): void {
    config(['backup.poll_interval_ms' => 250]);
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $callCount = 0;
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$callCount): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                $callCount++;

                return new CommandResult(0, 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock');
            }

            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(1));

    expect($result->timed_out)->toBeTrue()
        ->and($result->health_status)->toBe('timeout')
        ->and($callCount)->toBeGreaterThanOrEqual(2);

    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f') && str_contains($c, 'test-container'));
    expect($rmCmds)->toHaveCount(1); // pre-cleanup only
    $killCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker kill'));
    expect($killCmds)->toHaveCount(0);
});

it('TimeoutException on first inspect retries after usleep interval', function (): void {
    config(['backup.poll_interval_ms' => 250]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $callCount = 0;
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$callCount): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                $callCount++;
                if ($callCount === 1) {
                    throw new TimeoutException('SSH read timeout');
                }

                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $start = microtime(true);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple());
    $elapsedMs = (microtime(true) - $start) * 1000;

    expect($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(0)
        ->and($callCount)->toBeGreaterThanOrEqual(2)
        ->and($elapsedMs)->toBeGreaterThanOrEqual(250);
});

it('heartbeat count equals inspect count on instant-exit container', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $heartbeatCalls = 0;
    $backup = Backup::factory()->create(['server_id' => $server->id, 'status' => BackupStatus::RUNNING]);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine true', new PollOptions(
        heartbeat: function () use (&$heartbeatCalls) {
            $heartbeatCalls++;
        }
    ));

    $inspectCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '{{json .State}}'));
    expect($heartbeatCalls)->toBe(1)
        ->and($inspectCmds)->toHaveCount(1);
});

it('health check poll continues on "starting" health status', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"Health":{"Status":"starting"}}',
            '{"Running":true,"Health":{"Status":"healthy"}}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::forHealthCheck());

    expect($result->isHealthy())->toBeTrue()
        ->and($result->health_status)->toBe('healthy');

    $inspectCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker inspect --format') && str_contains($c, '{{json .State}}'));
    expect($inspectCmds)->toHaveCount(2);
});

it('pollExisting works for containers launched externally', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"ExitCode":0}',
            '{"Running":false,"ExitCode":0}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->pollExisting($server, 'test-container', 'container-id', PollOptions::simple());

    expect($result->isSuccess())->toBeTrue()
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(0);

    // No pre-cleanup or launch commands for pollExisting
    $launchCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d'));
    expect($launchCmds)->toHaveCount(0);

    $rmCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker rm -f'));
    expect($rmCmds)->toHaveCount(0);
});

it('killOnTimeout=false does not issue docker kill on timeout', function (): void {
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'health_timeout' => true,
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 100', new PollOptions(maxRunSeconds: 1, killOnTimeout: false));

    expect($result->timed_out)->toBeTrue();

    $killCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'docker kill') && str_contains($c, 'test-container'));
    expect($killCmds)->toHaveCount(0);
});

it('forHealthCheck uses correct config defaults for timeout and interval', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 120,
        'verification.poll_interval_ms' => 2000,
    ]);

    $options = PollOptions::forHealthCheck();

    expect($options->maxRunSeconds)->toBe(120)
        ->and($options->pollIntervalMs)->toBe(2000)
        ->and($options->checkHealth)->toBeTrue()
        ->and($options->killOnTimeout)->toBeFalse();
});

it('forBackup uses correct config defaults and heartbeats', function (): void {
    config([
        'backup.max_run_seconds' => 3600,
        'backup.poll_interval_ms' => 5000,
    ]);

    $options = PollOptions::forBackup(42);

    expect($options->maxRunSeconds)->toBe(3600)
        ->and($options->pollIntervalMs)->toBe(5000)
        ->and($options->checkHealth)->toBeFalse()
        ->and($options->killOnTimeout)->toBeTrue()
        ->and($options->heartbeat)->not->toBeNull();
});

it('forRestore uses correct config defaults and heartbeats', function (): void {
    config([
        'backup.max_run_seconds' => 3600,
        'backup.poll_interval_ms' => 5000,
    ]);

    $options = PollOptions::forRestore(99);

    expect($options->maxRunSeconds)->toBe(3600)
        ->and($options->pollIntervalMs)->toBe(5000)
        ->and($options->checkHealth)->toBeFalse()
        ->and($options->killOnTimeout)->toBeTrue()
        ->and($options->heartbeat)->not->toBeNull();
});

it('simple uses correct config defaults without heartbeat or health check', function (): void {
    config([
        'backup.max_run_seconds' => 7200,
        'backup.poll_interval_ms' => 5000,
    ]);

    $options = PollOptions::simple();

    expect($options->maxRunSeconds)->toBe(7200)
        ->and($options->pollIntervalMs)->toBe(5000)
        ->and($options->checkHealth)->toBeFalse()
        ->and($options->killOnTimeout)->toBeTrue()
        ->and($options->heartbeat)->toBeNull();
});

it('carries oom_killed=true on healthy result when state flag present', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"OOMKilled":true,"Health":{"Status":"healthy"}}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::forHealthCheck());

    expect($result->isHealthy())->toBeTrue()
        ->and($result->oom_killed)->toBeTrue();
});

it('carries oom_killed=true on unhealthy result when state flag present', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'inspect_sequence' => [
            '{"Running":true,"OOMKilled":true,"Health":{"Status":"unhealthy"}}',
        ],
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::forHealthCheck());

    expect($result->health_status)->toBe('unhealthy')
        ->and($result->oom_killed)->toBeTrue();
});

it('carries oom_killed=true on timed_out result when state flag present', function (): void {
    config(['backup.max_run_seconds' => 1]);
    Carbon::setTestNow(now());

    $server = Server::factory()->create();
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                return new CommandResult(0, 'container-id');
            }

            if (str_contains($command, 'docker inspect --format')) {
                return new CommandResult(0, '{"Running":true,"OOMKilled":true}');
            }

            if (str_contains($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 100', PollOptions::simple(1));

    expect($result->timed_out)->toBeTrue()
        ->and($result->oom_killed)->toBeTrue();
});

it('returns launch_timed_out carrying the configured budget when docker run times out', function (): void {
    config(['restore.container_launch_timeout_seconds' => 42]);

    $server = Server::factory()->create();
    $executed = [];
    $launchTimeouts = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'launch_timeout' => true,
    ]);

    // Wrap to capture the timeout passed to docker run -d
    $capturingExecutor = Mockery::mock(ServerExecutor::class);
    $capturingExecutor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeoutSeconds = null) use (&$executed, &$launchTimeouts): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker run -d')) {
                $launchTimeouts[] = $timeoutSeconds;

                throw new TimeoutException('SSH command timed out: docker run -d --name test-container alpine sleep 1');
            }

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $capturingExecutor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($capturingExecutor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', new PollOptions(classifyLaunchTimeout: true));

    expect($result->health_status)->toBe('launch_timed_out')
        ->and($result->timed_out)->toBeFalse()
        ->and($result->exit_code)->toBe(-1)
        ->and($result->launch_error)->toBe('docker run did not return within 42s')
        ->and($launchTimeouts)->toBe([42]);
});

it('propagates a connection-shaped launch timeout out of runAndPoll', function (): void {
    config(['restore.container_launch_timeout_seconds' => 42]);

    $server = Server::factory()->create();
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker run -d')) {
                throw new TimeoutException('SSH connection to db.example:22 timed out');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    $probe = new RemoteContainerProbe($executor);

    expect(fn () => $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', new PollOptions(classifyLaunchTimeout: true)))
        ->toThrow(TimeoutException::class, 'SSH connection to db.example:22 timed out');
});

it('records no docker pull when the image is already present', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, []);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(), 'alpine:latest');

    expect($result->health_status)->not->toBe('image_failed');

    $pulls = collect($executed)->filter(fn ($c) => str_contains($c, 'docker pull'));
    expect($pulls)->toHaveCount(0);

    $inspects = collect($executed)->filter(fn ($c) => str_contains($c, 'docker image inspect'));
    expect($inspects)->toHaveCount(1);
});

it('records docker pull before run when the image is missing', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'image_missing' => true,
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(), 'alpine:latest');

    expect($result->health_status)->not->toBe('image_failed');

    $pullIndex = null;
    $runIndex = null;
    foreach ($executed as $i => $cmd) {
        if ($pullIndex === null && str_contains($cmd, 'docker pull')) {
            $pullIndex = $i;
        }
        if ($runIndex === null && str_contains($cmd, 'docker run -d')) {
            $runIndex = $i;
        }
    }
    expect($pullIndex)->not->toBeNull()
        ->and($runIndex)->not->toBeNull()
        ->and($pullIndex)->toBeLessThan($runIndex);
});

it('returns image_failed and records no run when pull fails', function (): void {
    $server = Server::factory()->create();
    $executed = [];

    $executor = cannedRemoteContainerProbeExecutor($server, $executed, [
        'image_missing' => true,
        'pull_failed' => true,
    ]);

    $probe = new RemoteContainerProbe($executor);
    $result = $probe->runAndPoll($server, 'test-container', 'docker run -d --name test-container alpine sleep 1', PollOptions::simple(), 'alpine:latest');

    expect($result->health_status)->toBe('image_failed')
        ->and($result->exit_code)->toBe(-1)
        ->and($result->launch_error)->toContain('could not be prepared');

    $runs = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run -d'));
    expect($runs)->toHaveCount(0);
});

it('maps each poll result to a restore-test failure class', function (): void {
    expect(ContainerPollResult::imageFailed('img', 'boom')->failureClass())
        ->toBe(RestoreTestFailureClass::ImagePrepare);

    expect(ContainerPollResult::launchTimedOut(42)->failureClass())
        ->toBe(RestoreTestFailureClass::ContainerCreate);

    expect(ContainerPollResult::launchFailed('pull access denied for repo')->failureClass())
        ->toBe(RestoreTestFailureClass::ImagePrepare);

    expect(ContainerPollResult::launchFailed('Got permission denied while trying to connect to the Docker daemon socket')->failureClass())
        ->toBe(RestoreTestFailureClass::ContainerCreate);

    expect(ContainerPollResult::launchFailed('container name already in use')->failureClass())
        ->toBe(RestoreTestFailureClass::ContainerCreate);

    expect(ContainerPollResult::unhealthy([
        'running' => true,
        'exit_code' => 1,
        'health' => ['status' => 'unhealthy', 'failing_streak' => null, 'log' => []],
        'oom_killed' => false,
    ])->failureClass())->toBe(RestoreTestFailureClass::Readiness);

    expect(ContainerPollResult::timedOut([
        'running' => true,
        'exit_code' => null,
        'health' => ['status' => 'starting', 'failing_streak' => null, 'log' => []],
        'oom_killed' => false,
    ])->failureClass())->toBe(RestoreTestFailureClass::Readiness);

    expect(ContainerPollResult::exited([
        'running' => false,
        'exit_code' => 1,
        'health' => null,
        'oom_killed' => false,
    ])->failureClass())->toBe(RestoreTestFailureClass::ContainerStart);

    expect((new ContainerPollResult(
        timed_out: false,
        exit_code: 2,
        health_status: 'no_healthcheck',
        state: ['running' => false, 'exit_code' => 2, 'health' => null, 'oom_killed' => false],
    ))->failureClass())->toBe(RestoreTestFailureClass::ContainerStart);

    expect(ContainerPollResult::healthy([
        'running' => true,
        'exit_code' => 0,
        'health' => ['status' => 'healthy', 'failing_streak' => null, 'log' => []],
        'oom_killed' => false,
    ])->failureClass())->toBeNull();

    expect(ContainerPollResult::exited([
        'running' => false,
        'exit_code' => 137,
        'health' => ['status' => 'starting', 'failing_streak' => null, 'log' => []],
        'oom_killed' => false,
    ])->failureClass())->toBe(RestoreTestFailureClass::ContainerStart);

    expect(ContainerPollResult::exited([
        'running' => false,
        'exit_code' => 0,
        'health' => ['status' => 'starting', 'failing_streak' => null, 'log' => []],
        'oom_killed' => false,
    ])->failureClass())->toBe(RestoreTestFailureClass::Readiness);
});
