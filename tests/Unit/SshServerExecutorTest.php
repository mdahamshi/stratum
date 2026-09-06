<?php

use App\Contracts\CommandResult;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Services\SshConnection;
use App\Services\SshServerExecutor;

beforeEach(function (): void {
    $this->server = new Server([
        'hostname' => '192.168.1.100',
        'ssh_port' => 22,
        'ssh_user' => 'stratum',
        'ssh_key' => '/home/stratum/.ssh/id_ed25519',
    ]);
    $this->ssh = Mockery::mock(SshConnection::class);
    $this->executor = new SshServerExecutor($this->ssh);
});

afterEach(function (): void {
    Mockery::close();
});

it('returns a CommandResult on successful execution', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->with($this->server->hostname, $this->server->ssh_port)
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->with($connectionResource, $this->server->ssh_user, $this->server->ssh_key)
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->with($connectionResource, 'uname -a')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->with($streamResource)
        ->andReturn(['stdout' => "Linux stratum 6.8.0\n", 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->with($connectionResource)
        ->andReturn(0);

    $result = $this->executor->execute($this->server, 'uname -a');

    expect($result)->toBeInstanceOf(CommandResult::class)
        ->and($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe("Linux stratum 6.8.0\n")
        ->and($result->stderr)->toBe('')
        ->and($result->successful())->toBeTrue();
});

it('preserves non-zero exit codes without treating them as SSH failures', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->andReturn(['stdout' => '', 'stderr' => 'command not found']);

    $this->ssh->shouldReceive('getExitStatus')
        ->andReturn(127);

    $result = $this->executor->execute($this->server, 'nonexistent-command');

    expect($result->exitCode)->toBe(127)
        ->and($result->stderr)->toBe('command not found')
        ->and($result->failed())->toBeTrue();
});

it('throws ConnectionException on connection failure', function (): void {
    $this->ssh->shouldReceive('connect')
        ->andThrow(new ConnectionException('Failed to connect to 192.168.1.100:22'));

    $this->executor->execute($this->server, 'uname -a');
})->throws(ConnectionException::class, 'Failed to connect to 192.168.1.100:22');

it('throws AuthenticationException on auth failure', function (): void {
    $connectionResource = fopen('php://memory', 'r');

    $this->ssh->shouldReceive('connect')
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->andThrow(new AuthenticationException('Public key authentication failed for stratum'));

    $this->executor->execute($this->server, 'uname -a');
})->throws(AuthenticationException::class, 'Public key authentication failed for stratum');

it('throws TimeoutException when connection times out', function (): void {
    $this->ssh->shouldReceive('connect')
        ->andThrow(new TimeoutException('Connection to 192.168.1.100:22 timed out'));

    $this->executor->execute($this->server, 'uname -a');
})->throws(TimeoutException::class, 'timed out');

it('drops the cached session after a TimeoutException so the next execute reconnects cleanly', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    // A timed-out command poisons phpseclib's exec channel, so the executor
    // must discard the cached session and reconnect for the next command.
    $this->ssh->shouldReceive('connect')
        ->twice()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->twice()
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->once()
        ->andThrow(new TimeoutException('SSH command timed out: du /big'));

    $this->ssh->shouldReceive('exec')
        ->once()
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->once()
        ->with($streamResource)
        ->andReturn(['stdout' => 'ok', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->once()
        ->with($connectionResource)
        ->andReturn(0);

    $caught = null;
    try {
        $this->executor->execute($this->server, 'du /big');
    } catch (TimeoutException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();

    $result = $this->executor->execute($this->server, 'echo hi');

    expect($result->stdout)->toBe('ok');
});

it('preserves stderr in CommandResult', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->andReturn([
            'stdout' => '',
            'stderr' => 'ls: cannot access \'/nonexistent\': No such file or directory',
        ]);

    $this->ssh->shouldReceive('getExitStatus')
        ->andReturn(2);

    $result = $this->executor->execute($this->server, 'ls /nonexistent');

    expect($result->stderr)
        ->toBe('ls: cannot access \'/nonexistent\': No such file or directory')
        ->and($result->exitCode)->toBe(2);
});

it('does not catch exceptions from other exception classes', function (): void {
    $this->ssh->shouldReceive('connect')
        ->andThrow(new InvalidArgumentException('bad arg'));

    $this->executor->execute($this->server, 'uname -a');
})->throws(InvalidArgumentException::class);

it('returns empty stdout and stderr for successful command with no output', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->andReturn(['stdout' => '', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->andReturn(0);

    $result = $this->executor->execute($this->server, 'true');

    expect($result->stdout)->toBe('')
        ->and($result->stderr)->toBe('')
        ->and($result->exitCode)->toBe(0)
        ->and($result->successful())->toBeTrue();
});

it('reuses one connection across execute calls for the same server', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->once()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->once()
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->twice()
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->twice()
        ->andReturn(['stdout' => "Linux stratum 6.8.0\n", 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->twice()
        ->andReturn(0);

    $this->executor->execute($this->server, 'uname -a');
    $this->executor->execute($this->server, 'lsb_release -a');

    expect(true)->toBeTrue();
});

it('opens a separate connection for each distinct server', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $other = new Server([
        'hostname' => '192.168.1.200',
        'ssh_port' => 22,
        'ssh_user' => 'stratum',
        'ssh_key' => '/home/stratum/.ssh/id_ed25519',
    ]);

    $this->ssh->shouldReceive('connect')
        ->twice()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->twice()
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->twice()
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->twice()
        ->andReturn(['stdout' => 'ok', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->twice()
        ->andReturn(0);

    $this->executor->execute($this->server, 'uname -a');
    $this->executor->execute($other, 'uname -a');

    expect(true)->toBeTrue();
});

it('reconnects cleanly for a server after it was disconnected', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->twice()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->twice()
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->times(2)
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->times(2)
        ->andReturn(['stdout' => 'ok', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->times(2)
        ->andReturn(0);

    $this->ssh->shouldReceive('disconnect')
        ->once()
        ->with($connectionResource);

    $this->executor->execute($this->server, 'uname -a');
    $this->executor->disconnect($this->server);
    $this->executor->execute($this->server, 'uname -a');

    expect(true)->toBeTrue();
});

it('disconnectAll closes every cached connection', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->once()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->once()
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->once()
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->once()
        ->andReturn(['stdout' => 'ok', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->once()
        ->andReturn(0);

    $this->ssh->shouldReceive('disconnect')
        ->once()
        ->with($connectionResource);

    $this->executor->execute($this->server, 'uname -a');
    $this->executor->disconnectAll();

    expect(true)->toBeTrue();
});

it('does not share a connection between servers that share hostname and port but differ in ssh_user', function (): void {
    $this->server->ssh_key = '/home/alice/.ssh/id_ed25519';

    $other = new Server([
        'hostname' => $this->server->hostname,
        'ssh_port' => $this->server->ssh_port,
        'ssh_user' => 'bob',
        'ssh_key' => '/home/bob/.ssh/id_ed25519',
    ]);

    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');
    $calledUsers = [];
    $calledKeys = [];

    $this->ssh->shouldReceive('connect')
        ->twice()
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->twice()
        ->withArgs(function ($connection, $username, $key) use (&$calledUsers, &$calledKeys): bool {
            $calledUsers[] = $username;
            $calledKeys[] = $key;

            return in_array($username, ['stratum', 'bob'], true);
        })
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->twice()
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->twice()
        ->andReturn(['stdout' => 'ok', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->twice()
        ->andReturn(0);

    $this->executor->execute($this->server, 'uname -a');
    $this->executor->execute($other, 'uname -a');

    expect($calledUsers)->toBe(['stratum', 'bob'])
        ->and($calledKeys)->toBe([
            '/home/alice/.ssh/id_ed25519',
            '/home/bob/.ssh/id_ed25519',
        ]);
});
