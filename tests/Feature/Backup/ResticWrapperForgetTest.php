<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function forgetPruneExecutor(array &$executed, string $logs = '', int $exitCode = 0, bool $launchFail = false): ServerExecutor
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

it('omits --host when the host is null', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetPruneExecutor($executed);
    $wrapper = new ResticWrapper($executor);

    $wrapper->forget($server, ['RESTIC_PASSWORD' => 'secret'], 7, 4, 12);

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'forget --keep-daily'));

    expect($runCmd)->toContain('forget --keep-daily 7 --keep-weekly 4 --keep-monthly 12 --prune --json')
        ->and($runCmd)->not->toContain('--host');
});

it('includes the quoted host when supplied', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetPruneExecutor($executed);
    $wrapper = new ResticWrapper($executor);

    $wrapper->forget($server, ['RESTIC_PASSWORD' => 'secret'], 7, 4, 12, 'stratum-web01');

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'forget --keep-daily'));

    expect($runCmd)->toContain("--host 'stratum-web01'");
});
