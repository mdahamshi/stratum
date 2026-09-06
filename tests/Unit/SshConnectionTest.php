<?php

use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Services\SshConnection;
use phpseclib4\Crypt\RSA;
use phpseclib4\Exception\ConnectionClosedException;
use phpseclib4\Exception\ServiceUnavailableException;
use phpseclib4\Exception\TimeoutException as SshTimeoutException;
use phpseclib4\Net\SSH2;
use RuntimeException;

beforeEach(function (): void {
    $this->connection = new SshConnection;
});

afterEach(function (): void {
    Mockery::close();
});

it('connects and returns an SSH2 session', function (): void {
    $handle = $this->connection->connect('192.168.1.100', 2222);

    expect($handle)->toBeInstanceOf(SSH2::class);
});

it('passes the default SSH timeout to phpseclib when none is configured', function (): void {
    $handle = (new SshConnection)->connect('192.168.1.100', 2222);

    expect($handle->getTimeout())->toBe(30);
});

it('passes a configured SSH timeout override to phpseclib', function (): void {
    $handle = (new SshConnection(45))->connect('192.168.1.100', 2222);

    expect($handle->getTimeout())->toBe(45);
});

it('throws AuthenticationException when no private key is configured', function (): void {
    $handle = $this->connection->connect('192.168.1.100', 22);

    $this->connection->authPublicKey($handle, 'stratum', '');
})->throws(AuthenticationException::class, 'No private key configured for stratum');

it('translates a ServiceUnavailableException into ConnectionException on auth', function (): void {
    $key = RSA::createKey(1024)->toString('PKCS8');

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('login')->andThrow(new ServiceUnavailableException('Cannot connect'));

    $this->connection->connect('192.168.1.100', 22);
    $this->connection->authPublicKey($ssh, 'stratum', $key);
})->throws(ConnectionException::class, 'Failed to connect to 192.168.1.100:22');

it('translates a phpseclib TimeoutException into TimeoutException on auth', function (): void {
    $key = RSA::createKey(1024)->toString('PKCS8');

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('login')->andThrow(new SshTimeoutException('timed out'));

    $this->connection->connect('192.168.1.100', 22);
    $this->connection->authPublicKey($ssh, 'stratum', $key);
})->throws(TimeoutException::class, 'timed out');

it('translates a ConnectionClosedException into ConnectionException on exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->andThrow(new ConnectionClosedException('closed'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
})->throws(ConnectionException::class, 'closed');

it('translates a phpseclib TimeoutException into TimeoutException on exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->andThrow(new SshTimeoutException('timed out'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
})->throws(TimeoutException::class, 'timed out');

it('translates a silent internal exec timeout into TimeoutException', function (): void {
    // phpseclib swallows an exec() that exceeds the read deadline internally:
    // it returns the partial output (empty here) and flips is_timeout, but
    // leaves the exec channel open. SshConnection must surface that as an app
    // TimeoutException so the executor can drop the poisoned session.
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->with('sleep 40')->andReturn('');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnTrue();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'sleep 40');
})->throws(TimeoutException::class, 'SSH command timed out: sleep 40');

it('assembles CommandResult fields from a successful exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->with('uname -a')->andReturn("Linux stratum\n");
    $ssh->shouldReceive('getStdError')->andReturn('warning');
    $ssh->shouldReceive('getExitStatus')->andReturn(0);
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, 'uname -a');

    $output = $this->connection->readStream($stream);
    $exitCode = $this->connection->getExitStatus($stream);

    expect($output)->toBe(['stdout' => "Linux stratum\n", 'stderr' => 'warning'])
        ->and($exitCode)->toBe(0);
});

it('preserves non-zero exit codes', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->with('false')->andReturn('');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturn(1);
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, 'false');

    expect($this->connection->getExitStatus($stream))->toBe(1);
});

it('returns empty output when exec was not called', function (): void {
    expect($this->connection->readStream(fopen('php://memory', 'r')))
        ->toBe(['stdout' => '', 'stderr' => '']);
});

it('lets unrelated RuntimeExceptions propagate as-is', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('exec')->andThrow(new RuntimeException('boom'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
})->throws(RuntimeException::class, 'boom');
