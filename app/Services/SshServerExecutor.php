<?php

namespace App\Services;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\Server;

/**
 * SSH-based implementation of ServerExecutor.
 *
 * All host interaction — discovery, classification, backup, restore, verification —
 * goes through this class. Callers never know or care whether the backend is SSH
 * or an agent. See architecture.md "Execution abstraction".
 */
class SshServerExecutor implements ServerExecutor
{
    /** @var array<string, mixed> */
    protected array $connections = [];

    public function __construct(
        protected SshConnection $ssh,
    ) {}

    /**
     * Execute a shell command on the given server.
     *
     * Reuses an already-authenticated connection for the same server across
     * calls within the current request/job, so discovery and probe commands
     * run against a single SSH session rather than one connection per command.
     *
     * $timeoutSeconds overrides the per-command read window for this call only
     * (default: the connection's own 30s). The window is reset for every
     * command so a long-running batched `du` never widens the deadline for the
     * commands that follow it in the same session.
     *
     * Implements trust-on-first-use (TOFU) host-key verification: on the first
     * successful connection the server's host key fingerprint is captured and
     * persisted; on every subsequent connection the presented fingerprint is
     * compared against the stored one. A mismatch throws HostKeyMismatchException.
     *
     * @throws ConnectionException Host unreachable or connection refused
     * @throws AuthenticationException Public key authentication failed
     * @throws HostKeyMismatchException Server host key changed since first connect
     * @throws TimeoutException SSH operation timed out
     */
    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $key = $this->identity($server);
        $connection = $this->connections[$key] ?? null;

        if ($connection === null) {
            $connection = $this->ssh->connect(
                $server->hostname,
                $server->ssh_port,
            );

            $this->ssh->authPublicKey(
                $connection,
                $server->ssh_user,
                $this->privateKey($server),
            );

            // TOFU host-key verification: capture or verify fingerprint
            // immediately after authentication, before any command runs.
            $this->verifyHostKey($server, $connection);

            $this->connections[$key] = $connection;
        }

        $this->ssh->setTimeout($connection, $timeoutSeconds ?? $this->ssh->getTimeout());

        try {
            $stream = $this->ssh->exec($connection, $command);
            $output = $this->ssh->readStream($stream);
            $exitCode = $this->ssh->getExitStatus($connection);
        } catch (ConnectionException|TimeoutException $e) {
            // A failed exec may leave phpseclib's exec channel in an unusable
            // state (e.g. a timed-out command never releases it). Drop the cached
            // session so the next execute() call establishes a fresh one instead
            // of reusing a tainted channel.
            unset($this->connections[$key]);

            throw $e;
        }

        return new CommandResult(
            exitCode: $exitCode,
            stdout: $output['stdout'],
            stderr: $output['stderr'],
        );
    }

    /**
     * Verify the server's host key using trust-on-first-use (TOFU).
     *
     * On first connect (null stored fingerprint), capture and persist the
     * fingerprint. On subsequent connects, compare against the stored value
     * and throw HostKeyMismatchException on mismatch.
     *
     * @throws HostKeyMismatchException If the presented host key differs from the stored fingerprint
     */
    protected function verifyHostKey(Server $server, mixed $connection): void
    {
        $fingerprint = $this->ssh->hostKeyFingerprint($connection);

        if ($server->host_key_fingerprint === null) {
            // First connect: store the fingerprint, but only for servers
            // already persisted in the DB. Transient test servers (from
            // HostConnectionTester) are verified in-memory but not saved.
            $server->host_key_fingerprint = $fingerprint;
            if ($server->exists) {
                $server->save();
            }
        } elseif ($server->host_key_fingerprint !== $fingerprint) {
            // Subsequent connect: mismatch → exception
            throw new HostKeyMismatchException(
                "Host key for {$server->hostname} has changed. Expected {$server->host_key_fingerprint}, got {$fingerprint}."
            );
        }
    }

    /**
     * Close the cached connection for a single server so the next execute()
     * call for it establishes a fresh session.
     *
     * Satisfies the ServerExecutor interface contract — hosts manage connection
     * lifecycle through the abstraction instead of binding to this concrete class.
     */
    public function disconnect(Server $server): void
    {
        $key = $this->identity($server);

        if (isset($this->connections[$key])) {
            $this->ssh->disconnect($this->connections[$key]);
            unset($this->connections[$key]);
        }
    }

    /**
     * Close all cached connections and clear the cache.
     *
     * Callers that finish a batch of host interaction (e.g. a Horizon job or
     * an HTTP request) should invoke this when done so idle SSH sessions don't
     * pile up in long-lived worker processes.
     */
    public function disconnectAll(): void
    {
        foreach ($this->connections as $connection) {
            $this->ssh->disconnect($connection);
        }

        $this->connections = [];
    }

    /**
     * Derive a stable cache key identifying the remote connection for a server.
     *
     * Keyed on the Server's own id combined with a hash of its connection
     * identity, so two Server records sharing a hostname:port never collide
     * (different ssh_user/ssh_key_id must not reuse the other's authenticated
     * session), and a key rotation for an existing Server (a changed
     * ssh_key_id) yields a fresh key that forces reconnect without an explicit
     * disconnect() call.
     *
     * The credential hash uses `hostname:port|ssh_user|ssh_key_id` — including
     * the current host target and SSH port so repointing a persisted server
     * (DNS target or port change) yields a fresh key, plus the per-user key
     * row, not the key content — so rotating to a newly generated key
     * invalidates the session even though the content is a different PEM.
     * (Each generated keypair is a distinct row with its own id, so a new key
     * always has a new ssh_key_id.) With the legacy `ssh_key` column gone in
     * 1.8, there is no content-based fallback.
     */
    public function identity(Server $server): string
    {
        $id = $server->getKey() ?? (string) $server->hostname.':'.$server->ssh_port;

        // Include hostname and port in the credential hash so repointing a
        // persisted server (DNS target or SSH port change) yields a fresh
        // cache key instead of reusing the stale session bound to the old host.
        $identity = $server->hostname.':'.$server->ssh_port.'|'.$server->ssh_user.'|'.($server->ssh_key_id ?? 'none');

        return $id.':'.md5($identity);
    }

    /**
     * Resolve the private key content to present for authentication.
     *
     * The key is read from the server's UserSshKey relation — the encrypted-cast
     * `private_key` column auto-decrypts on access. If the server references no
     * key (ssh_key_id null, e.g. the key was revoked), there is no credential to
     * present and authentication fails cleanly rather than silently connecting
     * with nothing or falling back to a removed legacy column.
     *
     * @throws AuthenticationException when no usable key is configured
     */
    protected function privateKey(Server $server): string
    {
        if ($server->ssh_key_id === null || $server->sshKey === null) {
            throw new AuthenticationException(
                "No SSH key configured for server {$server->hostname}"
            );
        }

        return $server->sshKey->private_key;
    }
}
