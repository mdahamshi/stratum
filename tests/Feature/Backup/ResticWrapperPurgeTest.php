<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;

uses(RefreshDatabase::class);

function purgeRepoExecutor(array &$executed, string $logs = '', int $exitCode = 0, bool $launchFail = false): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed, $logs, $exitCode, $launchFail): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'docker inspect --format')) {
                return new CommandResult(0, '{"Running":false,"ExitCode":'.$exitCode.'}');
            }

            if (str_contains($command, 'docker logs')) {
                return new CommandResult(0, $logs);
            }

            if (str_contains($command, 'docker run -d')) {
                if ($launchFail) {
                    return new CommandResult(1, '', 'launch error');
                }

                return new CommandResult(0, 'container-id');
            }

            return new CommandResult(0, '');
        });

    return $executor;
}

it('purges with forget --keep-last 0 --prune --json and no --host', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = purgeRepoExecutor($executed);
    $wrapper = new ResticWrapper($executor);

    $wrapper->purgeRepository($server, ['RESTIC_PASSWORD' => 'secret']);

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'forget --keep-last 0'));

    expect($runCmd)->toContain('forget --keep-last 0 --prune --json')
        ->and($runCmd)->not->toContain('--host');

    expect(collect($executed)->contains(
        fn ($c) => str_starts_with($c, 'docker rm -f') && str_contains($c, 'stratum-restic-purge-')
    ))->toBeTrue();
});

it('cleans up the container even on failure', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = purgeRepoExecutor($executed, logs: 'boom', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    try {
        $wrapper->purgeRepository($server, []);
    } catch (Throwable $e) {
        // expected
    }

    expect(collect($executed)->contains(
        fn ($c) => str_starts_with($c, 'docker rm -f') && str_contains($c, 'stratum-restic-purge-')
    ))->toBeTrue();
});

it('throws on non-zero exit', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = purgeRepoExecutor($executed, logs: 'some error', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->purgeRepository($server, []))
        ->toThrow(RuntimeException::class, 'Restic purge failed with exit code 1:');
});

it('uses a 6900s purge budget when the config key is absent', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = purgeRepoExecutor($executed);

    $probe = new class($executor) extends RemoteContainerProbe
    {
        public ?PollOptions $captured = null;

        public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
        {
            $this->captured = $options;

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

    $originalBackupConfig = config('backup');
    $backup = $originalBackupConfig;
    unset($backup['purge_timeout_seconds']);
    Config::set('backup', $backup);

    try {
        $wrapper->purgeRepository($server, []);
    } finally {
        Config::set('backup', $originalBackupConfig);
    }

    expect($probe->captured)->not->toBeNull();
    expect($probe->captured->maxRunSeconds)->toBe(6900);
});
