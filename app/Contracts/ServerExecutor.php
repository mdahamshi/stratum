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
}
