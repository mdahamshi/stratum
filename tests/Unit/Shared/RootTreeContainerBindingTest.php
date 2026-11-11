<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('resolves RootTree from the container', function (): void {
    expect(app(RootTree::class))->toBeInstanceOf(RootTree::class);
});

it('resolves RootTree through the provider binding and uses the container ServerExecutor', function (): void {
    // Bind a recording executor to observe the calls
    $executed = [];
    $mockExecutor = Mockery::mock(ServerExecutor::class);
    $mockExecutor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }
            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            return new CommandResult(0, '');
        });
    $mockExecutor->shouldReceive('disconnect')->andReturn(null);

    $recordingExecutor = new RootTreeRecordingExecutor($mockExecutor);
    $this->app->instance(ServerExecutor::class, $recordingExecutor);

    // Verify the provider binding exists and is a factory closure
    expect($this->app->bound(RootTree::class))->toBeTrue();
    $binding = $this->app->getBindings()[RootTree::class];
    expect($binding['concrete'])->toBeInstanceOf(Closure::class);

    // Resolve RootTree from container - should use the provider factory
    $rootTree = app(RootTree::class);
    expect($rootTree)->toBeInstanceOf(RootTree::class);

    // Call prepare and verify it went through our recording executor
    $server = Server::factory()->create();
    $rootTree->prepare($server, '/var/tmp/test/path');

    // The recording executor should have intercepted the prepare call
    expect($recordingExecutor->rootTreeCalls)->not->toBeEmpty();
    expect($recordingExecutor->rootTreeCalls[0]['method'])->toBe('prepare');
    // Path extraction is best-effort due to shell quoting; verify method was called
});
