<?php

use App\Contracts\CommandResult;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshConnection;
use App\Services\SshServerExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TEST_KEY_CONTENT = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW
QyNTUxOQAAACAEtD0vXqXO9Z2RpTu7mBj/8G9R7ug5gJd6Xo0bAbqQIQAAAJAtttBQLbbQ
UAAAAAtzc2gtZWQyNTUxOQAAACAEtD0vXqXO9Z2RpTu7mBj/8G9R7ug5gJd6Xo0bAbqQIQ
AAAECMEUsMEYC+F7tDcfYv3GXWM0trgQZJYK5zvMVMTHvG0AS0PS9epc71nZGlO7uYGP/w
b1Hu6DmAl3pejRsBupAhAAAAFG5hbmN5QGVkZW50aG9zdG9waWEAAA==
-----END OPENSSH PRIVATE KEY-----
KEY;

const TEST_KEY_CONTENT_2 = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW
QyNTUxOQAAACADV8bV8dHUMfVOm7gMqhj2eOBhsnF0u2+To2QT0kP9jQAAAJAvZG1dL2Rz
eAAAAAtzc2gtZWQyNTUxOQAAACADV8bV8dHUMfVOm7gMqhj2eOBhsnF0u2+To2QT0kP9jQ
AAAECUZlPZU6k3UrwBj7hSg7tV2a4JME3LPX6MkOCWNq2Csd8N5VJuBq26PHQnCX9dI65p
WN75jNqxl+LxC3bpq9LxZZA72p6Xje7AAAAFG5hbmN5QHdvcmtzdGF0aW9uAAAAAA=
-----END OPENSSH PRIVATE KEY-----
KEY;

const TEST_FINGERPRINT = 'SHA256:test-fingerprint-12345';
const TEST_FINGERPRINT_2 = 'SHA256:different-fingerprint-67890';

function serverBoundToKey(array $attributes = [], ?UserSshKey $key = null, ?User $user = null): Server
{
    $user ??= User::factory()->create();
    $key ??= boundUserSshKey(TEST_KEY_CONTENT, $user);

    $server = new Server(array_merge([
        'user_id' => $user->id,
        'name' => 'Test Server',
        'hostname' => '192.168.1.100',
        'ssh_port' => 22,
        'ssh_user' => 'stratum',
        'ssh_key_id' => $key->id,
        'host_key_fingerprint' => null,
        'preferred_backup_destination_id' => null,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ], $attributes));
    $server->save();

    $server->setRelation('sshKey', $key);

    return $server;
}

function otherServerWithNewKey(array $attributes = [], ?User $user = null): Server
{
    $user ??= User::factory()->create();
    $key = boundUserSshKey(TEST_KEY_CONTENT_2, $user);

    return serverBoundToKey(array_merge([
        'hostname' => '192.168.1.200',
        'ssh_key_id' => $key->id,
    ], $attributes), $key, $user);
}

function boundUserSshKey(string $privateKey, ?User $user = null): UserSshKey
{
    $user ??= User::factory()->create();

    return UserSshKey::factory()->create([
        'user_id' => $user->id,
        'label' => 'test-key',
        'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBNqOfqR5C3h9E3NvV4YVf5J1aK9Rr0o2qTk1WZ3YzA comment',
        'private_key' => $privateKey,
        'key_fingerprint' => 'SHA256:test-fingerprint',
    ]);
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = serverBoundToKey(user: $this->user);
    $this->ssh = Mockery::mock(SshConnection::class);
    $this->ssh->shouldReceive('getTimeout')->andReturn(30);
    $this->ssh->shouldReceive('hostKeyFingerprint')->andReturn(TEST_FINGERPRINT);
    $this->ssh->shouldReceive('setTimeout')->andReturnNull();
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
        ->with($connectionResource, $this->server->ssh_user, $this->server->sshKey->private_key)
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

it('applies a per-command timeout override and resets the default window for the next command', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->with($this->server->hostname, $this->server->ssh_port)
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')->andReturnTrue();

    // Long window for the batched du batch...
    $this->ssh->shouldReceive('setTimeout')->with($connectionResource, 600);
    $this->ssh->shouldReceive('exec')->with($connectionResource, 'du -sb /big')->andReturn($streamResource);

    // ...then the default 30s window is restored for the ordinary command.
    $this->ssh->shouldReceive('setTimeout')->with($connectionResource, 30);
    $this->ssh->shouldReceive('exec')->with($connectionResource, 'echo hi')->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')->andReturn(['stdout' => '', 'stderr' => '']);
    $this->ssh->shouldReceive('getExitStatus')->andReturn(0);

    $this->executor->execute($this->server, 'du -sb /big', 600);

    // The second command runs fine on the same session under the default window.
    $result = $this->executor->execute($this->server, 'echo hi');

    expect($result)->toBeInstanceOf(CommandResult::class);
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

    $firstResult = $this->executor->execute($this->server, 'uname -a');
    $secondResult = $this->executor->execute($this->server, 'lsb_release -a');

    expect($firstResult)->toBeInstanceOf(CommandResult::class)
        ->and($firstResult->successful())->toBeTrue()
        ->and($secondResult)->toBeInstanceOf(CommandResult::class)
        ->and($secondResult->successful())->toBeTrue();
});

it('opens a separate connection for each distinct server', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $other = otherServerWithNewKey();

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

    $firstResult = $this->executor->execute($this->server, 'uname -a');
    $secondResult = $this->executor->execute($other, 'uname -a');

    expect($firstResult)->toBeInstanceOf(CommandResult::class)
        ->and($firstResult->successful())->toBeTrue()
        ->and($secondResult)->toBeInstanceOf(CommandResult::class)
        ->and($secondResult->successful())->toBeTrue();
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
    $secondResult = $this->executor->execute($this->server, 'uname -a');

    expect($secondResult)->toBeInstanceOf(CommandResult::class)
        ->and($secondResult->successful())->toBeTrue();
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

    $result = $this->executor->execute($this->server, 'uname -a');
    $this->executor->disconnectAll();

    expect($result)->toBeInstanceOf(CommandResult::class)
        ->and($result->successful())->toBeTrue();
});

it('does not share a connection between servers that share hostname and port but differ in credentials', function (): void {
    $other = otherServerWithNewKey([
        'ssh_user' => 'bob',
    ]);

    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');
    $calledUsers = [];
    $calledKeys = [];

    $this->ssh->shouldReceive('connect')
        ->twice()
        ->withArgs(function ($host, $port): bool {
            return in_array($host, ['192.168.1.100', '192.168.1.200'], true) && $port === 22;
        })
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
        ->and($calledKeys)->toBe([TEST_KEY_CONTENT, TEST_KEY_CONTENT_2]);
});

it('throws AuthenticationException when the server has no SSH key configured', function (): void {
    $keyless = serverBoundToKey([
        'ssh_key_id' => null,
    ]);

    $keyless->setRelation('sshKey', null);

    $this->ssh->shouldReceive('connect')
        ->once()
        ->andReturn(fopen('php://memory', 'r'));

    $this->ssh->shouldReceive('authPublicKey')->never();

    $this->executor->execute($keyless, 'uname -a');
})->throws(AuthenticationException::class, 'No SSH key configured for server 192.168.1.100');

// TOFU host-key verification tests

it('persists the host key fingerprint on first connect', function (): void {
    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->with($this->server->hostname, $this->server->ssh_port)
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->with($connectionResource, $this->server->ssh_user, $this->server->sshKey->private_key)
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->with($connectionResource, 'true')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->with($streamResource)
        ->andReturn(['stdout' => '', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->with($connectionResource)
        ->andReturn(0);

    $this->executor->execute($this->server, 'true');

    $this->server->refresh();
    expect($this->server->host_key_fingerprint)->toBe(TEST_FINGERPRINT);
});

it('allows repeat connect with the same host key', function (): void {
    // Pre-set the fingerprint on the server
    $this->server->host_key_fingerprint = TEST_FINGERPRINT;
    $this->server->save();

    $connectionResource = fopen('php://memory', 'r');
    $streamResource = fopen('php://memory', 'r+');

    $this->ssh->shouldReceive('connect')
        ->with($this->server->hostname, $this->server->ssh_port)
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->with($connectionResource, $this->server->ssh_user, $this->server->sshKey->private_key)
        ->andReturnTrue();

    $this->ssh->shouldReceive('exec')
        ->with($connectionResource, 'true')
        ->andReturn($streamResource);

    $this->ssh->shouldReceive('readStream')
        ->with($streamResource)
        ->andReturn(['stdout' => '', 'stderr' => '']);

    $this->ssh->shouldReceive('getExitStatus')
        ->with($connectionResource)
        ->andReturn(0);

    $result = $this->executor->execute($this->server, 'true');

    expect($result->successful())->toBeTrue();
});

it('throws HostKeyMismatchException when the host key changes', function (): void {
    // Pre-set a different fingerprint on the server
    $this->server->host_key_fingerprint = TEST_FINGERPRINT_2;
    $this->server->save();

    // Mock returns a different fingerprint
    $this->ssh->shouldReceive('hostKeyFingerprint')->andReturn(TEST_FINGERPRINT);

    $connectionResource = fopen('php://memory', 'r');

    $this->ssh->shouldReceive('connect')
        ->with($this->server->hostname, $this->server->ssh_port)
        ->andReturn($connectionResource);

    $this->ssh->shouldReceive('authPublicKey')
        ->with($connectionResource, $this->server->ssh_user, $this->server->sshKey->private_key)
        ->andReturnTrue();

    $this->executor->execute($this->server, 'true');
})->throws(HostKeyMismatchException::class, 'Host key for 192.168.1.100 has changed');

it('changes the connection cache key when the server hostname changes', function (): void {
    $reflection = new ReflectionClass($this->executor);
    $method = $reflection->getMethod('identity');
    $method->setAccessible(true);

    $original = $method->invoke($this->executor, $this->server);

    $this->server->hostname = '10.0.0.5';

    $changed = $method->invoke($this->executor, $this->server);

    expect($changed)->not->toBe($original);
});

it('changes the connection cache key when the server SSH port changes', function (): void {
    $reflection = new ReflectionClass($this->executor);
    $method = $reflection->getMethod('identity');
    $method->setAccessible(true);

    $original = $method->invoke($this->executor, $this->server);

    $this->server->ssh_port = 2222;

    $changed = $method->invoke($this->executor, $this->server);

    expect($changed)->not->toBe($original);
});

it('keeps the same connection cache key for an unchanged server', function (): void {
    $reflection = new ReflectionClass($this->executor);
    $method = $reflection->getMethod('identity');
    $method->setAccessible(true);

    $first = $method->invoke($this->executor, $this->server);
    $second = $method->invoke($this->executor, $this->server);

    expect($second)->toBe($first);
});
