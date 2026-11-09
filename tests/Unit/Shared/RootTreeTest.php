<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->executed = [];
});

function cannedRootTreeExecutor(array &$executed, ?Throwable $throw = null, int $exitCode = 0): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $throw, $exitCode): CommandResult {
            $executed[] = $command;

            if ($throw !== null) {
                throw $throw;
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            return new CommandResult($exitCode, '');
        });

    return $executor;
}

it('prepare resolves uid/gid and runs the root-container preparation command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3');

    expect($this->executed)->toContain('id -u')
        ->and($this->executed)->toContain('id -g');

    $prep = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($prep)->toBe(
        "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint sh 'restic/restic:0.19.1' -c 'mkdir -p '\''/var/tmp/stratum/restores/1/2/3'\'' && chown 1000:1000 '\''/var/tmp/stratum/restores/1/2/3'\'''"
    );
});

it('prepare swallows throwables', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, new RuntimeException('boom')));

    $rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3');

    expect(true)->toBeTrue();
});

it('prepare refuses an empty path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $rootTree->prepare($this->server, '');

    expect($this->executed)->toBe([]);
});

it('prepare refuses the filesystem root', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $rootTree->prepare($this->server, '/');
    $rootTree->prepare($this->server, '///');

    expect($this->executed)->toBe([]);
});

it('remove runs the root-container removal command and returns success', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0));

    $result = $rootTree->remove($this->server, '/var/tmp/stratum/restores/1/2/3');

    expect($result)->toBeTrue();

    $rm = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint rm'));
    expect($rm)->toBe(
        "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/1/2/3'"
    );
});

it('remove returns false on a non-zero exit', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 1));

    expect($rootTree->remove($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();
});

it('remove swallows throwables and returns false', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, new RuntimeException('boom')));

    expect($rootTree->remove($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();
});

it('remove refuses an empty path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->remove($this->server, ''))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('remove refuses the filesystem root', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->remove($this->server, '/'))->toBeFalse()
        ->and($rootTree->remove($this->server, '///'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});
