<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\RestoreTreeKind;
use App\Models\Server;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->executed = [];
    $this->recordingExecutor = null;
});

/**
 * Canned executor for the retention teardown: `rm -rf` succeeds, anything else
 * throws — so a teardown that runs a command it should not cannot pass quietly.
 */
function cannedRetentionExecutor(array &$executed, ?Throwable $throw = null, int $rmExitCode = 0): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $throw, $rmExitCode): CommandResult {
            $executed[] = $command;

            if ($throw !== null) {
                throw $throw;
            }

            if (str_contains($command, '--entrypoint rm')) {
                return new CommandResult($rmExitCode, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    return $executor;
}

it('keeps a failed scratch tree while the retention window is open', function (): void {
    config(['restore.scratch_failed_retention_days' => 7]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    expect($retention->shouldRetain(RestoreTreeKind::SCRATCH_TEST, false))->toBeTrue()
        ->and($retention->retentionDays())->toBe(7);
});

it('removes a failed scratch tree once the window is zero', function (): void {
    config(['restore.scratch_failed_retention_days' => 0]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    expect($retention->shouldRetain(RestoreTreeKind::SCRATCH_TEST, false))->toBeFalse();
});

it('never keeps a failed restore target, whatever the window says', function (int $days): void {
    config(['restore.scratch_failed_retention_days' => $days]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    expect($retention->shouldRetain(RestoreTreeKind::RESTORE_TARGET, false))->toBeFalse();
})->with([0, 7, 30]);

it('keeps a completed restore target: it is the delivered data', function (): void {
    config(['restore.scratch_failed_retention_days' => 7]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    expect($retention->shouldRetain(RestoreTreeKind::RESTORE_TARGET, true))->toBeTrue();
});

it('keeps nothing after a PASSED verified restore test: proof is not evidence', function (): void {
    config(['restore.scratch_failed_retention_days' => 7]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    expect($retention->shouldRetain(RestoreTreeKind::SCRATCH_TEST, true))->toBeFalse();
});

it('tearDown removes a failed restore target via the injected RootTree', function (): void {
    // The shipped retention window is non-zero; a failed restore is still torn
    // down, because a partial tree is never the data the user asked for.
    expect((int) config('restore.scratch_failed_retention_days'))->toBeGreaterThan(0);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    $retention->tearDown($this->server, '/var/tmp/stratum/restores/1/2/3', RestoreTreeKind::RESTORE_TARGET, false);

    // Assert the consumer routed through the injected RootTree double
    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/2/3');
});

it('tearDown quotes a path carrying a quote via the injected RootTree', function (): void {
    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    $retention->tearDown($this->server, "/var/tmp/it's/3", RestoreTreeKind::RESTORE_TARGET, false);

    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe("/var/tmp/it's/3");
});

it('tearDown leaves a retained tree alone (no RootTree call)', function (RestoreTreeKind $kind, bool $succeeded): void {
    config(['restore.scratch_failed_retention_days' => 7]);

    $executor = cannedRetentionExecutor($this->executed);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    $retention->tearDown($this->server, '/var/tmp/stratum/restores/1/2', $kind, $succeeded);

    expect($this->recordingExecutor->rootTreeCalls)->toBe([]);
})->with([
    'retained failed scratch tree' => [RestoreTreeKind::SCRATCH_TEST, false],
    'delivered restore target' => [RestoreTreeKind::RESTORE_TARGET, true],
]);

it('tearDown survives a dead session instead of masking the run outcome', function (): void {
    $executor = cannedRetentionExecutor($this->executed, new RuntimeException('SSH connection closed'));
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention(
        $executor,
        $rootTree
    );

    $retention->tearDown($this->server, '/var/tmp/stratum/restores/1/2/3', RestoreTreeKind::RESTORE_TARGET, false);

    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/2/3');
});

it('tearDown does not throw and logs a warning when root-container removal fails', function (): void {
    $path = '/var/tmp/stratum/restores/1/2/3';
    $kind = RestoreTreeKind::RESTORE_TARGET;

    Log::spy();
    Log::shouldReceive('warning')->once()->with('restore tree removal failed', ['path' => $path, 'kind' => $kind->value]);

    $executor = cannedRetentionExecutor($this->executed, null, 1);
    [$rootTree, $this->recordingExecutor] = recordingRootTree($executor);
    $retention = new RestoreTreeRetention($executor, $rootTree);

    $retention->tearDown($this->server, $path, $kind, false);

    expect($this->recordingExecutor->rootTreeCalls)->toHaveCount(1)
        ->and($this->recordingExecutor->rootTreeCalls[0]['method'])->toBe('remove')
        ->and($this->recordingExecutor->rootTreeCalls[0]['path'])->toBe($path);
});
