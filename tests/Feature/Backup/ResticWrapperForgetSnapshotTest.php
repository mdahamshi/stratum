<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function forgetSnapExecutor(array &$executed, string $logs = '', int $exitCode = 0, bool $launchFail = false): ServerExecutor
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

it('forgets a snapshot with the quoted id and --json, without --prune', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetSnapExecutor($executed);
    $wrapper = new ResticWrapper($executor);

    $wrapper->forgetSnapshot($server, ['RESTIC_PASSWORD' => 'secret'], 'snap-123');

    $runCmd = collect($executed)->first(fn ($c) => str_contains($c, 'docker run -d') && str_contains($c, 'forget'));

    expect($runCmd)->toContain("forget 'snap-123' --json")
        ->and($runCmd)->not->toContain('--prune')
        ->and($runCmd)->not->toContain('--no-lock')
        ->and($runCmd)->not->toContain('--host');

    expect(collect($executed)->contains(
        fn ($c) => str_starts_with($c, 'docker rm -f') && str_contains($c, 'stratum-restic-forget-snap-')
    ))->toBeTrue();
});

it('treats an already-forgotten snapshot as success', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetSnapExecutor($executed, logs: 'no matching snapshot found', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    $wrapper->forgetSnapshot($server, [], 'snap-gone');

    expect(collect($executed)->contains(
        fn ($c) => str_starts_with($c, 'docker rm -f') && str_contains($c, 'stratum-restic-forget-snap-')
    ))->toBeTrue();
});

it('throws on a non-zero exit with a non-matching tail', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetSnapExecutor($executed, logs: 'some other error', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->forgetSnapshot($server, [], 'snap-x'))
        ->toThrow(RuntimeException::class, 'Restic forget failed with exit code 1:');
});

it('throws the launch message on launch failure', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetSnapExecutor($executed, launchFail: true);
    $wrapper = new ResticWrapper($executor);

    expect(fn () => $wrapper->forgetSnapshot($server, [], 'snap-x'))
        ->toThrow(RuntimeException::class, 'Failed to launch restic forget container:');
});

it('calls cleanupContainer even on failure', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = forgetSnapExecutor($executed, logs: 'boom', exitCode: 1);
    $wrapper = new ResticWrapper($executor);

    try {
        $wrapper->forgetSnapshot($server, [], 'snap-x');
    } catch (Throwable $e) {
        // expected
    }

    expect(collect($executed)->contains(
        fn ($c) => str_starts_with($c, 'docker rm -f') && str_contains($c, 'stratum-restic-forget-snap-')
    ))->toBeTrue();
});
