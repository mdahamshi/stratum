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

/**
 * Fake RootTree that uses the canned executor.
 */
function fakeRootTreeForScratchSweeper(array &$executed, ServerExecutor $executor): RootTree
{
    return new RootTree($executor);
}

it('removes every expired tree find reports', function (): void {
    $listing = "{$this->root}/11\n{$this->root}/12\n";

    $executor = cannedSweepExecutor($this->executed, $listing);
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([
        "{$this->root}/11",
        "{$this->root}/12",
    ]);

    expect(collect($this->executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm'))->values()->all())->toBe([
        "docker run --rm -v '{$this->root}':'{$this->root}' --entrypoint rm 'restic/restic:0.19.1' -rf '{$this->root}/11'",
        "docker run --rm -v '{$this->root}':'{$this->root}' --entrypoint rm 'restic/restic:0.19.1' -rf '{$this->root}/12'",
    ]);
});

it('passes the configured retention window and the server-scoped root to find', function (): void {
    config(['restore.scratch_failed_retention_days' => 3]);

    $executor = cannedSweepExecutor($this->executed, '');
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));
    $sweeper->sweep($this->server, $this->root);

    $find = collect($this->executed)->first(fn ($c) => str_starts_with($c, 'find '));

    expect($find)->toStartWith("find '{$this->root}'")
        ->and($find)->toContain('-mindepth 1 -maxdepth 1 -type d -mtime +3');
});

it('sweeps nothing when the retention window is zero', function (): void {
    config(['restore.scratch_failed_retention_days' => 0]);

    $executor = cannedSweepExecutor($this->executed, "{$this->root}/11\n");
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([])
        ->and($this->executed)->toBe([]);
});

it('refuses to sweep a misconfigured root (empty or filesystem root)', function (): void {
    $executor = cannedSweepExecutor($this->executed, "/etc\n/var\n");
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));

    expect($sweeper->sweep($this->server, ''))->toBe([])
        ->and($sweeper->sweep($this->server, '/'))->toBe([])
        ->and($sweeper->sweep($this->server, '///'))->toBe([])
        ->and($this->executed)->toBe([]);
});

it('ignores a reported path outside the server-scoped root', function (): void {
    $executor = cannedSweepExecutor($this->executed, "/etc/ssh\n{$this->root}/../99\n");
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe([])
        ->and(collect($this->executed)->filter(fn ($c) => str_contains($c, '--entrypoint rm')))->toHaveCount(0);
});

it('ignores blank lines from find', function (): void {
    $executor = cannedSweepExecutor($this->executed, "\n  \n{$this->root}/11\n\n");
    $sweeper = new ScratchRetentionSweeper($executor, fakeRootTreeForScratchSweeper($this->executed, $executor));
    $removed = $sweeper->sweep($this->server, $this->root);

    expect($removed)->toBe(["{$this->root}/11"]);
});
