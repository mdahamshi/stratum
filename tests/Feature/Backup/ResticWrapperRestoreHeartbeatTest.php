<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function restoreHeartbeatExecutor(): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command): CommandResult {
            if (str_contains($command, 'docker logs')) {
                return new CommandResult(0, '');
            }

            return new CommandResult(0, '');
        });

    return $executor;
}

it('invokes the onHeartbeat callback on every poll during restore', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executor = restoreHeartbeatExecutor();

    $pollCount = 3;
    $heartbeatCalls = 0;

    $probe = new class($executor, $pollCount) extends RemoteContainerProbe
    {
        public int $pollCount;

        public function __construct(ServerExecutor $executor, int $pollCount)
        {
            parent::__construct($executor);
            $this->pollCount = $pollCount;
        }

        public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
        {
            if ($options->onPoll !== null) {
                for ($i = 0; $i < $this->pollCount; $i++) {
                    ($options->onPoll)();
                }
            }

            return new ContainerPollResult(
                timed_out: false,
                exit_code: 0,
                health_status: 'exited',
                state: ['running' => false, 'exit_code' => 0, 'health' => null],
            );
        }

        public function cleanupContainer(Server $server, string $containerName): void
        {
            // no-op
        }
    };

    $wrapper = new ResticWrapper($executor, $probe);

    $wrapper->restore($server, 'snap', '/target', [], [], null, function () use (&$heartbeatCalls): void {
        $heartbeatCalls++;
    });

    expect($heartbeatCalls)->toBe($pollCount);
});

it('does not require the onHeartbeat callback (optional)', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executor = restoreHeartbeatExecutor();

    $probe = new class($executor) extends RemoteContainerProbe
    {
        public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
        {
            if ($options->onPoll !== null) {
                ($options->onPoll)();
            }

            return new ContainerPollResult(
                timed_out: false,
                exit_code: 0,
                health_status: 'exited',
                state: ['running' => false, 'exit_code' => 0, 'health' => null],
            );
        }

        public function cleanupContainer(Server $server, string $containerName): void
        {
            // no-op
        }
    };

    $wrapper = new ResticWrapper($executor, $probe);

    expect(fn () => $wrapper->restore($server, 'snap', '/target', []))->not->toThrow(Throwable::class);
});

it('refuses a colon-containing host path at the bind-mount seam', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executor = restoreHeartbeatExecutor();

    $probe = new class($executor) extends RemoteContainerProbe
    {
        public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
        {
            return new ContainerPollResult(
                timed_out: false,
                exit_code: 0,
                health_status: 'exited',
                state: ['running' => false, 'exit_code' => 0, 'health' => null],
            );
        }

        public function cleanupContainer(Server $server, string $containerName): void
        {
            // no-op
        }
    };

    $wrapper = new ResticWrapper($executor, $probe);

    try {
        $wrapper->restore($server, 'snap', '/target:colon', []);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('/target:colon')
            ->and($e->getMessage())->toContain('docker -v cannot carry it');
    }
});
