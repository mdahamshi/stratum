<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\ConnectionException;
use App\Models\Server;
use App\Services\Shared\RootTree;
use App\Services\Verification\ScratchRetentionSweeper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->executed = [];
    $this->recordingExecutor = null;
    $this->root = "/var/tmp/stratum/restores/scratch-test/{$this->server->getKey()}";
});

/**
 * Canned executor for the retention sweep: `find` answers with a fixed
 * listing, everything else is captured so the test can assert what was
 * removed. The docker listing commands of the stack teardown (task-864)
 * answer from $dockerListings, keyed by the exact listing command, and
 * default to an empty listing.
 *
 * @param  array<string, string>  $dockerListings
 */
function cannedSweepExecutor(array &$executed, string $findStdout, array $dockerListings = []): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $findStdout, $dockerListings): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, $findStdout);
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker ')) {
                return new CommandResult(0, $dockerListings[$command] ?? '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    return $executor;
}

it('removes every expired tree find reports', function (): void {
    $listing = "{$this->root}/11\n{$this->root}/12\n";

    $executor = cannedSweepExecutor($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([
        "{$this->root}/11",
        "{$this->root}/12",
    ]);

    // Assert the consumer routed through the injected RootTree double
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(2)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/11")
        ->and($this->recordingExecutor->rootTreeCalls[1]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[1]['path'])->toBe("{$this->root}/12");
});

it('passes the configured retention window and the server-scoped root to find', function (): void {
    config(['restore.scratch_failed_retention_days' => 3]);

    $executor = cannedSweepExecutor($this->executed, '');
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $sweeper->sweep($this->server, $this->root);

    $find = collect($this->executed)->first(fn ($c) => str_starts_with($c, 'find '));

    expect($find)->toStartWith("find '{$this->root}'")
        ->and($find)->toContain('-mindepth 1 -maxdepth 1 -type d -mtime +3');
});

it('sweeps nothing when the retention window is zero', function (): void {
    config(['restore.scratch_failed_retention_days' => 0]);

    $executor = cannedSweepExecutor($this->executed, "{$this->root}/11\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([])
        ->and($this->recordingExecutor->rootTreeCalls)->toBe([]);
});

it('refuses to sweep a misconfigured root (empty or filesystem root)', function (): void {
    $executor = cannedSweepExecutor($this->executed, "/etc\n/var\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);

    expect($sweeper->sweep($this->server, ''))->toBe([])
        ->and($sweeper->sweep($this->server, '/'))->toBe([])
        ->and($sweeper->sweep($this->server, '///'))->toBe([])
        ->and($this->recordingExecutor->rootTreeCalls)->toBe([]);
});

it('ignores a reported path outside the server-scoped root', function (): void {
    $executor = cannedSweepExecutor($this->executed, "/etc/ssh\n{$this->root}/../99\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([])
        ->and($this->recordingExecutor->rootTreeCalls)->toBe([]);
});

it('ignores blank lines from find', function (): void {
    $executor = cannedSweepExecutor($this->executed, "\n  \n{$this->root}/11\n\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe(["{$this->root}/11"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/11");
});

/*
|--------------------------------------------------------------------------
| Scratch stack teardown (task-864)
|--------------------------------------------------------------------------
|
| Removing a reaped tree is the last reliable moment to also stop whatever
| stack it left behind: an orphaned run's containers, volumes and networks
| outlive their run whenever the process died mid-flight. The teardown is
| the same best-effort protocol the stale-run reaper applies — it never
| fails the sweep.
|
*/

it('tears down the scratch stack of every tree it removes', function (): void {
    $serverId = $this->server->getKey();

    $executor = cannedSweepExecutor($this->executed, "{$this->root}/11\n", [
        'docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run=11' => "container-a\ncontainer-b",
        "docker volume ls -q --filter name=stratum-verify-{$serverId}-11-" => "stratum-verify-{$serverId}-11-proj_data",
        "docker network ls -q --filter name=stratum-verify-{$serverId}-11-" => 'network-a',
    ]);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    // The tree ages out, and the stack it left behind goes with it.
    expect($removed)->toBe(["{$this->root}/11"])
        ->and($this->executed)->toContain('docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run=11')
        ->and($this->executed)->toContain("docker rm -f 'container-a' 'container-b'")
        ->and($this->executed)->toContain("docker volume ls -q --filter name=stratum-verify-{$serverId}-11-")
        ->and($this->executed)->toContain("docker volume rm 'stratum-verify-{$serverId}-11-proj_data'")
        ->and($this->executed)->toContain("docker network ls -q --filter name=stratum-verify-{$serverId}-11-")
        ->and($this->executed)->toContain("docker network rm 'network-a'");
});

it('never fails the sweep when stack teardown errors', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, "{$this->root}/11\n");
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            // Every stack-teardown command explodes.
            throw new RuntimeException("Unexpected command: {$command}");
        });
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);

    // The tree is still removed and the sweep still reports it — stack
    // cleanup is best-effort, never a reason to fail the sweep.
    expect($sweeper->sweep($this->server, $this->root))->toBe(["{$this->root}/11"]);
});

it('skips stack teardown when a removed tree has no numeric run id', function (): void {
    // `find` output is untrusted: a basename that is not a run id must never
    // be interpolated into a docker command.
    $executor = cannedSweepExecutor($this->executed, "{$this->root}/not-a-run\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    // The tree itself is still swept — only the stack teardown is skipped.
    $teardownListings = collect($this->executed)
        ->filter(fn ($c) => str_starts_with($c, 'docker ps -aq')
            || str_starts_with($c, 'docker volume ls')
            || str_starts_with($c, 'docker network ls'))
        ->all();

    expect($removed)->toBe(["{$this->root}/not-a-run"])
        ->and($teardownListings)->toBe([]);
});

it('stops tearing down further trees once the host is unreachable', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            $this->executed[] = $command;

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, "{$this->root}/11\n{$this->root}/12\n");
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            // Stack teardown listings fail at the connection level: the host
            // went down mid-sweep.
            throw new ConnectionException('host unreachable');
        });
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new ScratchRetentionSweeper($executor, $rootTree);
    $removed = $sweeper->sweep($this->server, $this->root);

    $teardownListings = collect($this->executed)
        ->filter(fn ($c) => str_starts_with($c, 'docker ps -aq')
            || str_starts_with($c, 'docker volume ls')
            || str_starts_with($c, 'docker network ls'))
        ->values()
        ->all();

    // Both trees are still swept (find and the rm already succeeded), but
    // only the first tree's container listing was attempted.
    expect($removed)->toBe(["{$this->root}/11", "{$this->root}/12"])
        ->and($teardownListings)->toBe([
            'docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run=11',
        ]);
});
