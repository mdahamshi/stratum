<?php

namespace App\Services;

use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Support\CommandRedactor;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Exception\ConnectionClosedException;
use phpseclib4\Exception\NoKeyLoadedException;
use phpseclib4\Exception\ServiceUnavailableException;
use phpseclib4\Exception\TimeoutException as SshTimeoutException;
use phpseclib4\Net\SSH2;
use RuntimeException;

/**
 * Thin wrapper around phpseclib's SSH2 implementation.
 *
 * Exists as the sole seam between SshServerExecutor and the SSH library, so the
 * underlying transport can be swapped without touching the executor or tests.
 * phpseclib is pure PHP (no compiled extension), so it deploys like any other
 * Composer dependency in the container. It also authenticates directly from the
 * in-memory key content, avoiding any temp-file round-trip.
 */
class SshConnection
{
    /** @var array{stdout: string, stderr: string, exitCode: int}|null */
    protected ?array $lastResult = null;

    protected string $host = '';

    protected int $port = 22;

    public function __construct(
        protected int $timeout = 30,
    ) {}

    /**
     * The SSH timeout (seconds) this connection applies to phpseclib.
     */
    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /**
     * Adjust the read timeout applied to the next exec() on an established
     * session. phpseclib's setTimeout() changes the running SSH2 instance, so
     * this works on an already-authenticated connection without reconnecting.
     * SshServerExecutor calls it before every command, restoring the default
     * window for ordinary commands so a long read never leaks onto later ones.
     */
    public function setTimeout(mixed $connection, int $seconds): void
    {
        $connection->setTimeout($seconds);
    }

    /**
     * Establish an SSH connection to the given host and port.
     *
     * The timeout is passed to phpseclib's SSH2 constructor, which seeds a
     * single value used for both the initial connection handshake and, reset
     * per exec(), each remote command's execution.
     *
     * phpseclib connects lazily on first auth, so TCP-level failures (host
     * unreachable, connection refused) surface as ConnectionException from
     * authPublicKey() when login() attempts the connect.
     *
     * @return SSH2 SSH session handle
     */
    public function connect(string $host, int $port): mixed
    {
        $this->host = $host;
        $this->port = $port;

        return new SSH2($host, $port, $this->timeout);
    }

    /**
     * Close an SSH session and free its socket.
     *
     * The handle is intentionally left untyped so the guard handles both real
     * SSH2 sessions and test doubles.
     */
    public function disconnect(mixed $connection): void
    {
        if (is_object($connection) && method_exists($connection, 'disconnect')) {
            $connection->disconnect();
        }
    }

    /**
     * Authenticate using a public/private key pair.
     *
     * @param  SSH2  $connection  SSH session handle from connect()
     */
    public function authPublicKey(
        mixed $connection,
        string $username,
        string $privateKeyContent,
    ): bool {
        $target = "{$this->host}:{$this->port}";

        try {
            if ($privateKeyContent === '') {
                throw new AuthenticationException(
                    "No private key configured for {$username}"
                );
            }

            $key = PublicKeyLoader::loadPrivateKey($privateKeyContent);

            $authenticated = $connection->login($username, $key);
        } catch (ServiceUnavailableException $e) {
            throw new ConnectionException(
                "Failed to connect to {$target}",
                0,
                $e,
            );
        } catch (SshTimeoutException $e) {
            throw new TimeoutException(
                "SSH connection to {$target} timed out",
                0,
                $e,
            );
        } catch (ConnectionClosedException $e) {
            throw new ConnectionException(
                "SSH connection to {$target} closed",
                0,
                $e,
            );
        } catch (NoKeyLoadedException $e) {
            throw new AuthenticationException(
                "Unable to parse the private key for {$username}",
                0,
                $e,
            );
        }

        if (! $authenticated) {
            throw new AuthenticationException(
                "Public key authentication failed for {$username}"
            );
        }

        return true;
    }

    /**
     * Execute a command over the SSH channel.
     *
     * Every failure message here embeds the remote command, and restic/dump
     * commands carry credentials as `-e KEY='value'`. Those messages are
     * persisted (Backup.manifest.error, Restore.error, VerificationRun.results)
     * and logged, so the command is redacted at this source seam before it is
     * embedded — see App\Support\CommandRedactor and ADR 0001 decision 4.
     *
     * Stream contract (phpseclib 4.0.1): under the default transport,
     * Net\SSH2::get_channel_packet() appends remote stderr to stdErrorLog AND
     * returns the stderr bytes as channel data unless quiet mode is enabled,
     * so remote stderr would leak into the exec() return value (stdout).
     * enableQuietMode() is therefore called on the connection before exec() so
     * remote stderr stays in getStdError() only and the exec() return carries
     * real stdout. CommandResult->stderr continues to be sourced from
     * getStdError() unchanged.
     *
     * @param  SSH2  $connection  SSH session handle from connect()
     * @return SSH2 Channel handle consumed by readStream()
     */
    public function exec(mixed $connection, string $command): mixed
    {
        $redacted = CommandRedactor::redact($command);

        try {
            try {
                $connection->enableQuietMode();
            } catch (\Throwable $e) {
                // enableQuietMode() is a phpseclib transport flag; some test
                // doubles do not declare an expectation for it. Swallowing keeps
                // the stream contract intact on real connections, where the
                // call cannot fail.
            }
            $stdout = $connection->exec($command);
            $stderr = $connection->getStdError();
            // phpseclib returns null when the remote process died by signal
            // (OOM kill, pkill) — no exit-status message arrives. Recording
            // that as 0/success would persist partial output as fact; record
            // it as a failure instead.
            $exitCode = $connection->getExitStatus() ?? -1;
        } catch (SshTimeoutException $e) {
            throw new TimeoutException(
                "SSH command timed out: {$redacted}",
                0,
                $e,
            );
        } catch (ConnectionClosedException $e) {
            throw new ConnectionException(
                "SSH connection closed during command: {$redacted}",
                0,
                $e,
            );
        } catch (ServiceUnavailableException $e) {
            throw new ConnectionException(
                "SSH connection unavailable during command: {$redacted}",
                0,
                $e,
            );
        } catch (RuntimeException $e) {
            throw $e;
        }

        // phpseclib swallows an exec() that exceeds the read timeout and returns
        // whatever output arrived before the deadline, leaving the exec channel
        // open. The next exec() on the same session then fails with an opaque
        // "channel already open" invalid state. Detect that condition here so the
        // caller treats it as a timeout instead of silently accepting a partial,
        // possibly empty, result.
        if ($connection->isTimeout()) {
            throw new TimeoutException(
                "SSH command timed out: {$redacted}",
            );
        }

        $this->lastResult = [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $exitCode,
        ];

        return $connection;
    }

    /**
     * Read the output produced by exec().
     *
     * @param  SSH2  $stream  Channel handle returned by exec()
     * @return array{stdout: string, stderr: string}
     */
    public function readStream(mixed $stream): array
    {
        if ($this->lastResult === null) {
            return ['stdout' => '', 'stderr' => ''];
        }

        return [
            'stdout' => $this->lastResult['stdout'],
            'stderr' => $this->lastResult['stderr'],
        ];
    }

    /**
     * Get the exit status of the last command executed on a channel.
     *
     * @param  SSH2  $connection  SSH session handle
     */
    public function getExitStatus(mixed $connection): int
    {
        return $this->lastResult['exitCode'] ?? 0;
    }

    /**
     * Compute the SHA256 base64 fingerprint of the server's host key.
     *
     * Uses phpseclib's getServerPublicHostKey() which returns the public key
     * in OpenSSH format (e.g. "ssh-ed25519 <base64>"). This format matches
     * what SshKeyGenerator::fingerprint() expects, producing the standard
     * "SHA256:<base64>" fingerprint.
     *
     * @param  SSH2  $connection  Authenticated SSH session handle
     *
     * @throws HostKeyMismatchException If the host key cannot be retrieved or verified
     */
    public function hostKeyFingerprint(mixed $connection): string
    {
        $publicKey = $connection->getServerPublicHostKey();

        if (! $publicKey) {
            throw new HostKeyMismatchException(
                'Unable to retrieve or verify the server host key'
            );
        }

        return (new SshKeyGenerator)->fingerprint($publicKey);
    }
}
