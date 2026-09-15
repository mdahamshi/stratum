<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Services\HostConnectionTester;
use Mockery\MockInterface;
use Tests\TestCase;

uses(TestCase::class);

function makeTesterServer(): Server
{
    return new Server([
        'hostname' => '192.168.1.100',
        'ssh_port' => 22,
        'ssh_user' => 'stratum',
    ]);
}

test('the connectivity test succeeds when the host answers the benign command', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, ''));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeTrue()
        ->and($result->errorMessage)->toBeNull();
});

test('it runs only a benign command and disconnects the session', function (): void {
    $server = makeTesterServer();
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->once()->with($server, 'true')->andReturn(new CommandResult(0, ''));
    $executor->shouldReceive('disconnect')->once()->with($server);

    (new HostConnectionTester($executor))->test($server);
});

test('a connection exception maps to a distinct could-not-connect message', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new ConnectionException('refused'));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeFalse()
        ->and($result->failedWithMessage())->toContain('Could not connect');
});

test('an authentication exception maps to a distinct auth-failed message', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new AuthenticationException('bad key'));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeFalse()
        ->and($result->failedWithMessage())->toContain('authentication failed');
});

test('a timeout exception maps to a distinct timed-out message', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new TimeoutException('hung'));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeFalse()
        ->and($result->failedWithMessage())->toContain('timed out');
});

test('a host key mismatch exception maps to a distinct host-key-changed message', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new HostKeyMismatchException('key changed'));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeFalse()
        ->and($result->failedWithMessage())->toContain('host key has changed');
});

test('the four failure messages are distinct from one another', function (): void {
    $connection = (new HostConnectionTester(tap(Mockery::mock(ServerExecutor::class), function (MockInterface $m): void {
        $m->shouldReceive('execute')->andThrow(new ConnectionException('c'));
        $m->shouldReceive('disconnect');
    })))->test(makeTesterServer());

    $auth = (new HostConnectionTester(tap(Mockery::mock(ServerExecutor::class), function (MockInterface $m): void {
        $m->shouldReceive('execute')->andThrow(new AuthenticationException('a'));
        $m->shouldReceive('disconnect');
    })))->test(makeTesterServer());

    $timeout = (new HostConnectionTester(tap(Mockery::mock(ServerExecutor::class), function (MockInterface $m): void {
        $m->shouldReceive('execute')->andThrow(new TimeoutException('t'));
        $m->shouldReceive('disconnect');
    })))->test(makeTesterServer());

    $hostKey = (new HostConnectionTester(tap(Mockery::mock(ServerExecutor::class), function (MockInterface $m): void {
        $m->shouldReceive('execute')->andThrow(new HostKeyMismatchException('k'));
        $m->shouldReceive('disconnect');
    })))->test(makeTesterServer());

    $messages = collect([$connection, $auth, $timeout, $hostKey])->map(fn ($r) => $r->failedWithMessage());

    expect($messages->unique()->count())->toBe(4);
});

test('a non-zero exit from the benign command is treated as a failure', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturn(new CommandResult(1, '', 'denied'));
    $executor->shouldReceive('disconnect');

    $result = (new HostConnectionTester($executor))->test(makeTesterServer());

    expect($result->ok)->toBeFalse();
});
