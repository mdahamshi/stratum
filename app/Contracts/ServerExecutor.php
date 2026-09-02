<?php

namespace App\Contracts;

use App\Models\Server;

/**
 * Abstraction for executing commands on a remote server.
 *
 * Every host interaction — discovery, classification, backup, restore, verification —
 * goes through this interface. Callers never know or care whether the backend is SSH
 * or an agent. See architecture.md "Execution abstraction".
 */
interface ServerExecutor
{
    /**
     * Execute a shell command on the given server.
     *
     * @return CommandResult Exit code, stdout, and stderr from the command.
     *
     * @throws \RuntimeException If the connection or execution fails (not on non-zero exit code).
     */
    public function execute(Server $server, string $command): CommandResult;

    /**
     * Close and evict the cached connection for a single server.
     *
     * A caller that finishes a batch of host interaction against one server should
     * release that server's session without affecting other servers' cached
     * connections. Subsequent execute() calls for the same server establish a
     * fresh session.
     *
     * This lives on the interface (not just the SSH implementation) so host code
     * can manage connection lifecycle through the abstraction rather than binding
     * to a concrete executor.
     */
    public function disconnect(Server $server): void;
}
