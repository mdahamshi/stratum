<?php

namespace App\Enums;

/**
 * Lifecycle state of a server's connection + storage scan.
 *
 * `create`/`reScan` set CONNECTING before dispatching ServerDiscoveryJob; the
 * job flips DISCOVERING between the probe and storage discovery, then CONNECTED
 * on success or FAILED (with last_scan_error) on one of the SSH failures.
 * HOST_KEY_MISMATCH is a terminal variant of FAILED: the remote host presented
 * a key that does not match the stored one (TOFU), surfaced distinctly so the
 * show page can prompt for explicit key re-acceptance instead of a blind retry.
 * PENDING is the column default for rows created before the async-scan flow.
 */
enum ServerConnectionStatus: string
{
    case PENDING = 'pending';
    case CONNECTING = 'connecting';
    case DISCOVERING = 'discovering';
    case CONNECTED = 'connected';
    case FAILED = 'failed';

    /**
     * Terminal: the remote host presented a key that does not match the stored
     * one (trust-on-first-use mismatch — possible MITM or a legitimate server
     * reinstall). Set by ServerDiscoveryJob's typed HostKeyMismatchException
     * catch so the show page can distinguish it from a generic SSH failure and
     * prompt for explicit re-acceptance rather than retrying blindly.
     */
    case HOST_KEY_MISMATCH = 'host_key_mismatch';

    /**
     * True while a scan is expected to be in flight (the server pages should
     * poll and show progress rather than terminal facts).
     */
    public function isActive(): bool
    {
        return in_array($this, [self::PENDING, self::CONNECTING, self::DISCOVERING], true);
    }
}
