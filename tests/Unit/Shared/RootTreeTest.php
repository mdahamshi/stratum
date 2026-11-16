<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->executed = [];
});

function cannedRootTreeExecutor(array &$executed, ?Throwable $throw = null, int $exitCode = 0, ?string $uidOutput = null, ?string $gidOutput = null): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $throw, $exitCode, $uidOutput, $gidOutput): CommandResult {
            $executed[] = $command;

            if ($throw !== null) {
                throw $throw;
            }

            if ($command === 'id -u') {
                return new CommandResult(0, $uidOutput ?? "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, $gidOutput ?? "1000\n");
            }

            return new CommandResult($exitCode, '');
        });

    return $executor;
}

function cannedRootTreeExecutorWithUidGid(array &$executed, string $uid, string $gid, ?Throwable $throw = null, int $exitCode = 0): ServerExecutor
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $throw, $exitCode): CommandResult {
            $executed[] = $command;

            if ($throw !== null) {
                throw $throw;
            }

            // Should NOT be called since uid/gid are passed explicitly
            if ($command === 'id -u' || $command === 'id -g') {
                throw new RuntimeException('id -u/id -g should not be called when uid/gid are provided');
            }

            return new CommandResult($exitCode, '');
        });

    return $executor;
}

it('prepare resolves uid/gid and runs the root-container preparation command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $result = $rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3');

    expect($result)->toBeTrue()
        ->and($this->executed)->toContain('id -u')
        ->and($this->executed)->toContain('id -g');

    $prep = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($prep)->toBe(
        "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint sh 'restic/restic:0.19.1' -c 'mkdir -p '\''/var/tmp/stratum/restores/1/2/3'\'' && chown 1000:1000 '\''/var/tmp/stratum/restores/1/2/3'\'''"
    );
});

it('prepare returns false on a non-zero exit', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree prepare failed', Mockery::on(function (array $context): bool {
        return ($context['path'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exit_code'] ?? null) === 1;
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 1));

    expect($rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();
});

it('prepare returns false on a throwable', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree prepare failed', Mockery::on(function (array $context): bool {
        return ($context['path'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exception'] ?? null) === RuntimeException::class
            && ($context['message'] ?? null) === 'boom';
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, new RuntimeException('boom')));

    expect($rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();
});

it('prepare returns false for an invalid uid without running the docker command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'not-a-number'));

    expect($rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('prepare returns false for a relative path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepare($this->server, 'relative/path'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepare returns false for a dot-segment path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepare($this->server, '/var/tmp/./stratum'))->toBeFalse()
        ->and($rootTree->prepare($this->server, '/var/tmp/../stratum'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepare refuses an empty path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepare($this->server, ''))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepare refuses the filesystem root', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepare($this->server, '/'))->toBeFalse()
        ->and($rootTree->prepare($this->server, '///'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepareAll resolves uid/gid and runs the root-container preparation command for multiple paths', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $result = $rootTree->prepareAll($this->server, [
        '/var/tmp/stratum/restores/1/2/3',
        '/var/tmp/stratum/restores/1/2/4',
        '/var/tmp/stratum/restores/1/3/5',
    ]);

    expect($result)->toBeTrue()
        ->and($this->executed)->toContain('id -u')
        ->and($this->executed)->toContain('id -g');

    $prep = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($prep)->toContain('docker run')
        ->toContain('mkdir -p')
        ->toContain('chown 1000:1000')
        ->toContain("'/var/tmp/stratum/restores/1/2/3'")
        ->toContain("'/var/tmp/stratum/restores/1/2/4'")
        ->toContain("'/var/tmp/stratum/restores/1/3/5'");
});

it('prepareAll runs the root-container preparation command with provided uid/gid (skips id probes)', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000'));

    $result = $rootTree->prepareAll($this->server, [
        '/var/tmp/stratum/restores/1/2/3',
        '/var/tmp/stratum/restores/1/2/4',
    ], '1000', '1000');

    expect($result)->toBeTrue();

    $prep = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($prep)->toContain('docker run')
        ->toContain('mkdir -p')
        ->toContain('chown 1000:1000')
        ->toContain("'/var/tmp/stratum/restores/1/2/3'")
        ->toContain("'/var/tmp/stratum/restores/1/2/4'");

    // id -u and id -g should NOT have been called
    $idCalls = array_filter($this->executed, fn (string $c): bool => $c === 'id -u' || $c === 'id -g');
    expect($idCalls)->toBe([]);
});

it('prepareAll returns false on a non-zero exit', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree prepare failed', Mockery::on(function (array $context): bool {
        return ($context['paths'] ?? null) === ['/var/tmp/stratum/restores/1/2/3']
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exit_code'] ?? null) === 1;
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 1));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3']))->toBeFalse();
});

it('prepareAll returns false on a non-zero exit with provided uid/gid', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000', null, 1));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3'], '1000', '1000'))->toBeFalse();
});

it('prepareAll returns false on a throwable', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree prepare failed', Mockery::on(function (array $context): bool {
        return ($context['paths'] ?? null) === ['/var/tmp/stratum/restores/1/2/3']
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exception'] ?? null) === RuntimeException::class
            && ($context['message'] ?? null) === 'boom';
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, new RuntimeException('boom')));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3']))->toBeFalse();
});

it('prepareAll returns false on a throwable with provided uid/gid', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000', new RuntimeException('boom')));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3'], '1000', '1000'))->toBeFalse();
});

it('prepareAll returns false for an invalid uid without running the docker command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'not-a-number'));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3']))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('prepareAll returns false for an invalid provided uid without running the docker command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, 'not-a-number', '1000'));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3'], 'not-a-number', '1000'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('prepareAll logs and returns false when the identity probe returns non-numeric output (garbage identity)', function (): void {
    Log::spy();
    Log::shouldReceive('warning')
        ->once()
        ->with('root tree prepare failed', Mockery::on(function (array $context): bool {
            return ($context['paths'] ?? null) === ['/var/tmp/stratum/restores/1/2/3']
                && ($context['server'] ?? null) === $this->server->id
                && ($context['reason'] ?? null) === 'identity probe returned no numeric uid/gid';
        }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'nobody', 'nobody'));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/stratum/restores/1/2/3']))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('prepareAll returns true for an empty array', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, []))->toBeTrue()
        ->and($this->executed)->toBe([]);
});

it('prepareAll refuses an empty path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, ['']))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepareAll refuses the filesystem root', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, ['/']))->toBeFalse()
        ->and($rootTree->prepareAll($this->server, ['///']))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepareAll refuses a relative path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, ['relative/path']))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepareAll refuses a dot-segment path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, ['/var/tmp/./stratum']))->toBeFalse()
        ->and($rootTree->prepareAll($this->server, ['/var/tmp/../stratum']))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepareAll refuses a non-string path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->prepareAll($this->server, [123]))->toBeFalse()
        ->and($this->executed)->toBe([]);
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
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree remove failed', Mockery::on(function (array $context): bool {
        return ($context['path'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exception'] ?? null) === RuntimeException::class
            && ($context['message'] ?? null) === 'boom';
    }));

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

it('remove refuses a relative path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->remove($this->server, 'relative/path'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('remove refuses a dot-segment path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->remove($this->server, '/var/tmp/./stratum'))->toBeFalse()
        ->and($rootTree->remove($this->server, '/var/tmp/../stratum'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('move runs the root-container move command and returns success', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    $result = $rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4');

    expect($result)->toBeTrue();

    $mv = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh') && str_contains($c, 'mv '));
    expect($mv)->toBe(
        "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint sh 'restic/restic:0.19.1' -c 'mv '\''/var/tmp/stratum/restores/1/2/3'\'' '\''/var/tmp/stratum/restores/1/2/4'\'' && chown 1000:1000 '\''/var/tmp/stratum/restores/1/2/4'\'''"
    );
});

it('move runs the root-container move command with provided uid/gid (skips id probes)', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000'));

    $result = $rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4', '1000', '1000');

    expect($result)->toBeTrue();

    $mv = collect($this->executed)->first(fn (string $c): bool => str_contains($c, '--entrypoint sh') && str_contains($c, 'mv '));
    expect($mv)->toBe(
        "docker run --rm -v '/var/tmp/stratum/restores/1/2':'/var/tmp/stratum/restores/1/2' --entrypoint sh 'restic/restic:0.19.1' -c 'mv '\''/var/tmp/stratum/restores/1/2/3'\'' '\''/var/tmp/stratum/restores/1/2/4'\'' && chown 1000:1000 '\''/var/tmp/stratum/restores/1/2/4'\'''"
    );

    // id -u and id -g should NOT have been called
    $idCalls = array_filter($this->executed, fn (string $c): bool => $c === 'id -u' || $c === 'id -g');
    expect($idCalls)->toBe([]);
});

it('move returns false on a non-zero exit', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree move failed', Mockery::on(function (array $context): bool {
        return ($context['source'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
            && ($context['destination'] ?? null) === '/var/tmp/stratum/restores/1/2/4'
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exit_code'] ?? null) === 1;
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 1));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse();
});

it('move returns false on a non-zero exit with provided uid/gid', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000', null, 1));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4', '1000', '1000'))->toBeFalse();
});

it('move swallows throwables and returns false', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once()->with('root tree move failed', Mockery::on(function (array $context): bool {
        return ($context['source'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
            && ($context['destination'] ?? null) === '/var/tmp/stratum/restores/1/2/4'
            && ($context['server'] ?? null) === $this->server->id
            && ($context['exception'] ?? null) === RuntimeException::class
            && ($context['message'] ?? null) === 'boom';
    }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, new RuntimeException('boom')));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse();
});

it('move swallows throwables and returns false with provided uid/gid', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, '1000', '1000', new RuntimeException('boom')));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4', '1000', '1000'))->toBeFalse();
});

it('move returns false for an invalid uid without running the docker command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'not-a-number'));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('move returns false for an invalid provided uid without running the docker command', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutorWithUidGid($this->executed, 'not-a-number', '1000'));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4', 'not-a-number', '1000'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('move refuses an empty path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->move($this->server, '', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse()
        ->and($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', ''))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('move refuses the filesystem root', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->move($this->server, '/', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse()
        ->and($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('move refuses a relative path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->move($this->server, 'relative/path', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse()
        ->and($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', 'relative/path'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('move refuses a dot-segment path', function (): void {
    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed));

    expect($rootTree->move($this->server, '/var/tmp/./stratum', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse()
        ->and($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/../stratum'))->toBeFalse()
        ->and($this->executed)->toBe([]);
});

it('prepare logs and returns false when the identity probe returns non-numeric output (garbage identity)', function (): void {
    Log::spy();
    Log::shouldReceive('warning')
        ->once()
        ->with('root tree prepare failed', Mockery::on(function (array $context): bool {
            return ($context['path'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
                && ($context['server'] ?? null) === $this->server->id
                && ($context['reason'] ?? null) === 'identity probe returned no numeric uid/gid';
        }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'nobody', 'nobody'));

    expect($rootTree->prepare($this->server, '/var/tmp/stratum/restores/1/2/3'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});

it('move logs and returns false when the identity probe returns non-numeric output (garbage identity)', function (): void {
    Log::spy();
    Log::shouldReceive('warning')
        ->once()
        ->with('root tree move failed', Mockery::on(function (array $context): bool {
            return ($context['source'] ?? null) === '/var/tmp/stratum/restores/1/2/3'
                && ($context['destination'] ?? null) === '/var/tmp/stratum/restores/1/2/4'
                && ($context['server'] ?? null) === $this->server->id
                && ($context['reason'] ?? null) === 'identity probe returned no numeric uid/gid';
        }));

    $rootTree = new RootTree(cannedRootTreeExecutor($this->executed, null, 0, 'nobody', 'nobody'));

    expect($rootTree->move($this->server, '/var/tmp/stratum/restores/1/2/3', '/var/tmp/stratum/restores/1/2/4'))->toBeFalse();

    $hasDocker = collect($this->executed)->contains(fn (string $c): bool => str_contains($c, '--entrypoint sh'));
    expect($hasDocker)->toBeFalse();
});
