<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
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
 * Canned executor for the retention sweep: `find` answers with a fixed listing,
 * everything else is captured so the test can assert what was removed.
 */
function cannedSweepExecutor(array &$executed, string $findStdout): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $findStdout): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, $findStdout);
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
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
