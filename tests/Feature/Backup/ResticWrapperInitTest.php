<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function initRepoExecutor(array &$executed, string $logs = '', int $exitCode = 1): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed, $logs, $exitCode): CommandResult {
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
                return new CommandResult(0, 'container-id');
            }

            return new CommandResult(0, '');
        });

    return $executor;
}

it('refuses to initialize over an existing repository with a different password', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: 'Fatal: config file already exists', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']))
        ->toThrow(RuntimeException::class, 'A repository already exists at this path with a different password. A legacy record deleted before the tombstone must use the recovery kit or have the remote repository deleted manually.');
});

it('still reports a generic init failure for a fresh path', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: 'permission denied', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']))
        ->toThrow(RuntimeException::class, 'restic init failed with exit code');
});

it('treats a non-repository already exists log as a generic init failure', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();
    $executed = [];
    $executor = initRepoExecutor($executed, logs: 'Fatal: bucket already exists', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->initIfNeeded($server, ['RESTIC_PASSWORD' => 'secret']))
        ->toThrow(RuntimeException::class, 'restic init failed with exit code');
});
