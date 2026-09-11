<?php

namespace App\Enums;

/**
 * Lifecycle state of a server's connection + storage scan.
 *
 * `create`/`reScan` set CONNECTING before dispatching ServerDiscoveryJob; the
 * job flips DISCOVERING between the probe and storage discovery, then CONNECTED
 * on success or FAILED (with last_scan_error) on one of the three SSH failures.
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
     * True while a scan is expected to be in flight (the server pages should
     * poll and show progress rather than terminal facts).
     */
    public function isActive(): bool
    {
        return in_array($this, [self::PENDING, self::CONNECTING, self::DISCOVERING], true);
    }
}
