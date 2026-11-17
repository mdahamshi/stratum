<?php

use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Services\SshConnection;
use Illuminate\Support\Facades\Log;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

uses(TestCase::class);
use App\Support\CommandRedactor;
use phpseclib4\Exception\ConnectionClosedException;
use phpseclib4\Exception\ServiceUnavailableException;
use phpseclib4\Exception\TimeoutException as SshTimeoutException;
use phpseclib4\Net\SSH2;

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
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new ConnectionClosedException('closed'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
})->throws(ConnectionException::class, 'closed');

it('translates a phpseclib TimeoutException into TimeoutException on exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('sleep 40', Mockery::type(Closure::class))
        ->andThrow(new SshTimeoutException('timed out'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'sleep 40');
})->throws(TimeoutException::class, 'timed out');

it('translates a silent internal exec timeout into TimeoutException', function (): void {
    // phpseclib swallows an exec() that exceeds the read deadline internally:
    // it returns the partial output (empty here) and flips is_timeout, but
    // leaves the exec channel open. SshConnection must surface that as an app
    // TimeoutException so the executor can drop the poisoned session.
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('sleep 40', Mockery::type(Closure::class))->andReturn('');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnTrue();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'sleep 40');
})->throws(TimeoutException::class, 'SSH command timed out: sleep 40');

// --- Credential redaction (ADR 0001 decision 4) --------------------------------
//
// Every one of exec()'s four throw sites embeds the remote command, and restic /
// dump commands carry credentials as `-e KEY='value'` (ResticWrapper::buildResticCommand,
// DatabaseDumpEngine::buildPostgresDumpCommand). The message is persisted
// (Backup.manifest.error, Restore.error, VerificationRun.results) and logged, so
// redaction has to happen HERE, at the source seam — not at manifest-write time.

/**
 * The real command shape ResticWrapper::buildResticCommand() produces, credentials included.
 */
function resticCommandWithCredentials(): string
{
    return 'docker run -d --name stratum-restic-1-2'
        ." -e RESTIC_REPOSITORY='s3:bucket/path'"
        ." -e RESTIC_PASSWORD='hunter2-correct-horse'"
        ." -e AWS_ACCESS_KEY_ID='AKIAEXAMPLE'"
        ." -e AWS_SECRET_ACCESS_KEY='aws-secret-value'"
        .' restic/restic backup --json /srv/data';
}

it('redacts -e credential assignments from a phpseclib exec timeout message', function (): void {
    $command = resticCommandWithCredentials();

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new SshTimeoutException('timed out'));

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->exec($ssh, $command);
        $this->fail('Expected TimeoutException');
    } catch (TimeoutException $e) {
        expect($e->getMessage())
            ->not->toContain('hunter2-correct-horse')
            ->not->toContain('aws-secret-value')
            ->not->toContain('AKIAEXAMPLE')
            // The mask, and the surrounding command, stay visible — it is the
            // whole debugging signal (D3 "redact", not "delete").
            ->toContain('-e RESTIC_PASSWORD=***')
            ->toContain('-e AWS_SECRET_ACCESS_KEY=***')
            ->toContain('restic/restic backup --json /srv/data')
            ->toContain('stratum-restic-1-2');
    }
});

it('redacts -e credential assignments from the silent-internal-timeout message', function (): void {
    $command = resticCommandWithCredentials();

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andReturn('');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnTrue();

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->exec($ssh, $command);
        $this->fail('Expected TimeoutException');
    } catch (TimeoutException $e) {
        expect($e->getMessage())
            ->not->toContain('hunter2-correct-horse')
            ->not->toContain('aws-secret-value')
            ->toContain('-e RESTIC_PASSWORD=***');
    }
});

it('redacts -e credential assignments from a connection-closed-during-command message', function (): void {
    $command = resticCommandWithCredentials();

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new ConnectionClosedException('closed'));

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->exec($ssh, $command);
        $this->fail('Expected ConnectionException');
    } catch (ConnectionException $e) {
        expect($e->getMessage())
            ->not->toContain('hunter2-correct-horse')
            ->not->toContain('aws-secret-value')
            ->toContain('-e RESTIC_PASSWORD=***')
            ->toContain('SSH connection closed during command');
    }
});

it('redacts -e credential assignments from a connection-unavailable-during-command message', function (): void {
    $command = resticCommandWithCredentials();

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new ServiceUnavailableException('unavailable'));

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->exec($ssh, $command);
        $this->fail('Expected ConnectionException');
    } catch (ConnectionException $e) {
        expect($e->getMessage())
            ->not->toContain('hunter2-correct-horse')
            ->not->toContain('aws-secret-value')
            ->toContain('-e AWS_SECRET_ACCESS_KEY=***')
            ->toContain('SSH connection unavailable during command');
    }
});

it('leaves a credential-free command untouched in the failure message', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new SshTimeoutException('timed out'));

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->exec($ssh, 'uname -a');
        $this->fail('Expected TimeoutException');
    } catch (TimeoutException $e) {
        expect($e->getMessage())->toBe('SSH command timed out: uname -a');
    }
});

it('assembles CommandResult fields from a successful exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('uname -a', Mockery::type(Closure::class))
        ->andReturnUsing(function ($command, $callback) {
            $callback("Linux stratum\n");

            return null;
        });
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

it('calls enableQuietMode on the SSH2 handle before exec', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode')->once()->ordered();
    $ssh->shouldReceive('exec')->with('uname -a', Mockery::type(Closure::class))->andReturn('')->once()->ordered();
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturn(0);
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
});

it('preserves non-zero exit codes', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('false', Mockery::type(Closure::class))->andReturn('');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturn(1);
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, 'false');

    expect($this->connection->getExitStatus($stream))->toBe(1);
});

it('records a null exit status (remote process killed by signal) as failure', function (): void {
    // phpseclib returns null from getExitStatus() when the remote process dies
    // by signal — no exit-status message arrives (OOM kill, pkill). That must
    // not be coerced to 0/success: partial output recorded as fact is exactly
    // the failure mode the executor seam exists to prevent.
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('du -sb /data', Mockery::type(Closure::class))->andReturn('1024\t/data');
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, 'du -sb /data');

    expect($this->connection->getExitStatus($stream))->toBe(-1)
        ->and($this->connection->getExitStatus($stream))->not->toBe(0);
});

it('returns empty output when exec was not called', function (): void {
    expect($this->connection->readStream(fopen('php://memory', 'r')))
        ->toBe(['stdout' => '', 'stderr' => '']);
});

it('lets unrelated RuntimeExceptions propagate as-is', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->andThrow(new RuntimeException('boom'));

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->exec($ssh, 'uname -a');
})->throws(RuntimeException::class, 'boom');

// hostKeyFingerprint tests

it('computes SHA256 base64 fingerprint from server public host key', function (): void {
    // Mock SSH2 with a known Ed25519 public key
    $ssh = Mockery::mock(SSH2::class);
    $publicKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBNqOfqR5C3h9E3NvV4YVf5J1aK9Rr0o2qTk1WZ3YzA';
    $ssh->shouldReceive('getServerPublicHostKey')->andReturn($publicKey);

    $handle = $this->connection->connect('192.168.1.100', 22);
    $fingerprint = $this->connection->hostKeyFingerprint($ssh);

    expect($fingerprint)->toStartWith('SHA256:');
    // The exact fingerprint for the test key (ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBNqOfqR5C3h9E3NvV4YVf5J1aK9Rr0o2qTk1WZ3YzA)
    expect($fingerprint)->toBe('SHA256:9OnTCaL3zfXL2cpR1QPFmnJiIJayPj9Jcvb6Vhw9LHM=');
});

it('throws HostKeyMismatchException when getServerPublicHostKey returns null', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('getServerPublicHostKey')->andReturnNull();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $this->connection->hostKeyFingerprint($ssh);
})->throws(HostKeyMismatchException::class, 'Unable to retrieve or verify the server host key');

it('throws HostKeyMismatchException when getServerPublicHostKey returns false', function (): void {
    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('getServerPublicHostKey')->withNoArgs()->andReturnUsing(fn () => false);

    $handle = $this->connection->connect('192.168.1.100', 22);

    try {
        $this->connection->hostKeyFingerprint($ssh);
        throw new Exception('Expected HostKeyMismatchException was not thrown');
    } catch (HostKeyMismatchException $e) {
        expect($e->getMessage())->toBe('Unable to retrieve or verify the server host key');
    }
});

it('caps SSH exec output reads at 10 MB and drops a split tail line', function (): void {
    Log::spy();
    Log::shouldReceive('warning')->once();

    $cap = 10 * 1024 * 1024;
    $line = str_repeat('a', 99)."\n"; // 100 bytes per line
    $full = str_repeat($line, (int) ceil(($cap + 500) / 100));

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with('find / -printf %p\n', Mockery::type(Closure::class))
        ->andReturnUsing(function ($command, $callback) use ($full): ?string {
            foreach (str_split($full, 64 * 1024) as $chunk) {
                if ($callback($chunk) === true) {
                    return null;
                }
            }

            return null;
        });
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturn(0);
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, 'find / -printf %p\n');
    $output = $this->connection->readStream($stream);

    expect(strlen($output['stdout']))->toBeLessThanOrEqual($cap)
        ->and($output['stdout'])->toEndWith("\n");
});

it('fails loud at the exec read point when remote output exceeds the 10 MB cap', function (): void {
    Log::spy();

    $cap = 10 * 1024 * 1024;
    $command = 'find / -printf %p\n';
    $line = str_repeat('a', 99)."\n"; // 100 bytes per line

    Log::shouldReceive('warning')->once()->with(
        Mockery::on(function (string $message) use ($command): bool {
            return str_contains($message, $command)
                && str_contains($message, (string) SshConnection::OUTPUT_CAP_BYTES);
        }),
        Mockery::on(function (array $context): bool {
            return array_key_exists('cap', $context)
                && ! array_key_exists('limit', $context)
                && ! array_key_exists('max_bytes', $context);
        }),
    );

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with($command, Mockery::type(Closure::class))
        ->andReturnUsing(function ($command, $callback) use ($line, $cap): ?string {
            // Simulate phpseclib: feed chunks until the callback returns true,
            // then close the channel and return null.
            $sent = 0;
            while ($sent <= $cap + strlen($line)) {
                if ($callback($line) === true) {
                    return null;
                }
                $sent += strlen($line);
            }

            return null;
        });
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, $command);
    $output = $this->connection->readStream($stream);

    expect($this->connection->getExitStatus($stream))->toBe(-1)
        ->and(strlen($output['stdout']))->toBeLessThanOrEqual($cap)
        ->and($output['stdout'])->toEndWith("\n");
});

it('redacts credentials in the exec-path output-cap truncation warning', function (): void {
    Log::spy();

    $cap = 10 * 1024 * 1024;
    $command = resticCommandWithCredentials();
    $redacted = CommandRedactor::redact($command);
    $line = str_repeat('a', 99)."\n";

    Log::shouldReceive('warning')->once()->with(
        Mockery::on(function (string $message) use ($redacted): bool {
            return str_contains($message, $redacted)
                && ! str_contains($message, 'hunter2-correct-horse')
                && ! str_contains($message, 'aws-secret-value')
                && ! str_contains($message, 'AKIAEXAMPLE');
        }),
        Mockery::on(function (array $context) use ($redacted): bool {
            return isset($context['command'])
                && $context['command'] === $redacted
                && ! str_contains($context['command'], 'hunter2-correct-horse')
                && ! str_contains($context['command'], 'aws-secret-value')
                && ! str_contains($context['command'], 'AKIAEXAMPLE');
        }),
    );

    $ssh = Mockery::mock(SSH2::class);
    $ssh->shouldReceive('enableQuietMode');
    $ssh->shouldReceive('exec')->with($command, Mockery::type(Closure::class))
        ->andReturnUsing(function ($cmd, $callback) use ($line, $cap): ?string {
            $sent = 0;
            while ($sent <= $cap + strlen($line)) {
                if ($callback($line) === true) {
                    return null;
                }
                $sent += strlen($line);
            }

            return null;
        });
    $ssh->shouldReceive('getStdError')->andReturn('');
    $ssh->shouldReceive('getExitStatus')->andReturnNull();
    $ssh->shouldReceive('isTimeout')->andReturnFalse();

    $handle = $this->connection->connect('192.168.1.100', 22);
    $stream = $this->connection->exec($ssh, $command);
    $output = $this->connection->readStream($stream);

    expect($this->connection->getExitStatus($stream))->toBe(-1);
});
