<?php

namespace App\Services;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;

/**
 * SSH-based implementation of ServerExecutor.
 *
 * Phase 1 fills in the real SSH logic (connection pooling, key auth, sudoers
 * escalation). This stub exists so the contract is in place and nothing
 * downstream is tempted to shell out to SSH directly.
 */
class SshServerExecutor implements ServerExecutor
{
    public function execute(Server $server, string $command): CommandResult
    {
        throw new \RuntimeException('SSH execution not yet implemented — Phase 1.');
    }
}
