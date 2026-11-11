<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RemoteTreeSweeper;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->executed = [];
    $this->recordingExecutor = null;
    $this->root = "/var/tmp/stratum/restores/{$this->server->getKey()}";
});

/**
 * Canned executor for the retention sweep: `find` answers with a fixed listing,
 * everything else is captured so the test can assert what was removed.
 */
function cannedSweepExecutorForShared(array &$executed, string $findStdout, int $rmExitCode = 0): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $findStdout, $rmExitCode): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, $findStdout);
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult($rmExitCode, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    return $executor;
}

it('never passes a path outside the root to rm -rf (AGENTS.md rule 9 guard)', function (): void {
    // find returns paths inside the root AND a malicious path outside
    $listing = "{$this->root}/valid-tree\n/etc/passwd\n{$this->root}/../escape\n/var/tmp/stratum/restores/other-server/tree";

    $executor = cannedSweepExecutorForShared($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    // Only the valid direct child should be removed
    expect($removed)->toBe(["{$this->root}/valid-tree"]);

    // Assert the consumer routed through the injected RootTree double
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/valid-tree");
});

it('ignores a reported path that is a sibling of the root (dirname guard)', function (): void {
    $listing = "{$this->root}/valid\n/var/tmp/stratum/restores/other-server/sibling";

    $executor = cannedSweepExecutorForShared($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe(["{$this->root}/valid"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/valid");
});

it('ignores a reported path that is a parent directory traversal (..)', function (): void {
    $listing = "{$this->root}/valid\n{$this->root}/../escape";

    $executor = cannedSweepExecutorForShared($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe(["{$this->root}/valid"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/valid");
});

it('ignores blank lines from find', function (): void {
    $listing = "\n  \n{$this->root}/valid\n\n";

    $executor = cannedSweepExecutorForShared($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe(["{$this->root}/valid"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/valid");
});

it('respects the keep-predicate (in-flight paths are not removed)', function (): void {
    $listing = "{$this->root}/kept\n{$this->root}/removed";

    $executor = cannedSweepExecutorForShared($this->executed, $listing);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => ["{$this->root}/kept"],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe(["{$this->root}/removed"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$this->root}/removed");
});

it('does not sweep when retention window is non-positive', function (): void {
    $executor = cannedSweepExecutorForShared($this->executed, "{$this->root}/tree\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 0,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe([])
        ->and($this->recordingExecutor->rootTreeCalls)->toBe([]);
});

it('refuses to sweep a misconfigured root (empty or filesystem root)', function (): void {
    $executor = cannedSweepExecutorForShared($this->executed, "/etc\n/var\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => '',
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    expect($sweeper->sweep($this->server))->toBe([])
        ->and($sweeper->sweep($this->server, '/'))->toBe([])
        ->and($sweeper->sweep($this->server, '///'))->toBe([])
        ->and($this->recordingExecutor->rootTreeCalls)->toBe([]);
});

it('allows root and retention days override per call', function (): void {
    $customRoot = "/custom/root/{$this->server->getKey()}";

    $executor = cannedSweepExecutorForShared($this->executed, "{$customRoot}/tree\n");
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root, // default root
        retentionDaysResolver: fn () => 7,           // default days
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    // Override both root and retention days
    $removed = $sweeper->sweep($this->server, $customRoot, 3);

    expect($removed)->toBe(["{$customRoot}/tree"]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("{$customRoot}/tree");

    $findCmd = collect($this->executed)->first(fn ($c) => str_starts_with($c, 'find '));
    expect($findCmd)->toStartWith("find '{$customRoot}'")
        ->and($findCmd)->toContain('-mtime +3');
});

it('does not report a path whose root-container removal failed and logs a warning', function (): void {
    $path = "{$this->root}/failed-tree";

    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree removal failed', ['path' => $path]);

    $executor = cannedSweepExecutorForShared($this->executed, "{$path}\n", 1);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $sweeper = new RemoteTreeSweeper(
        executor: $executor,
        rootResolver: fn (Server $s) => $this->root,
        retentionDaysResolver: fn () => 7,
        keepPredicate: fn (Server $s) => [],
        rootTree: $rootTree,
    );

    $removed = $sweeper->sweep($this->server);

    expect($removed)->toBe([]);
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe($path);
});
