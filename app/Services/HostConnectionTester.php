<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\Server;

/**
 * Pre-save connectivity check that runs one benign command over ServerExecutor.
 *
 * The frozen ServerExecutor contract exposes no probe-only method (confirmed in
 * Phase 1.7 — this is the gap §1.7 item 2 calls out); it is closed here without
 * widening the contract by simply running `execute($server, 'true')`. A host
 * that answers true is reachable and the presented key authenticates.
 *
 * The four SSH lifecycle exceptions map to four distinct, user-facing
 * outcomes (host unreachable vs. bad key vs. operation hung vs. host key
 * changed) so a user does not have to guess whether they typo'd the hostname
 * vs. the key. This is the reason Phase 1.1 made them separate catchable types.
 */
class HostConnectionTester
{
    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Run a benign connectivity command against the server.
     *
     * Returns a result rather than throwing so each distinct failure can be
     * rendered as its own message without the caller re-translating exception
     * types.
     */
    public function test(Server $server): ConnectionCheckResult
    {
        try {
            $result = $this->executor->execute($server, 'true');
        } catch (ConnectionException) {
            return ConnectionCheckResult::failed(__('Could not connect to the host. Check the hostname and SSH port.'));
        } catch (AuthenticationException) {
            return ConnectionCheckResult::failed(__('SSH authentication failed. Check the SSH user and private key.'));
        } catch (TimeoutException) {
            return ConnectionCheckResult::failed(__('Connecting to the host timed out. Check that the host is reachable on the given port.'));
        } catch (HostKeyMismatchException) {
            return ConnectionCheckResult::failed(__('The host key has changed since the last connection. This may indicate a MITM attack or a legitimate server reinstall. Explicit acceptance is required.'));
        } finally {
            $this->executor->disconnect($server);
        }

        return $result->successful()
            ? ConnectionCheckResult::ok()
            : ConnectionCheckResult::failed(__('The host rejected the connection command. Check the SSH configuration.'));
    }
}
