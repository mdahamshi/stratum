<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A storage-discovery command came back non-zero, so the run learned nothing
 * about the host's storage.
 *
 * Raised for the `docker ps -q` enumeration step (phase-16 audit item 16j):
 * a transient Docker daemon blip is NOT an empty host, and returning an empty
 * collection would let the scan owner record CONNECTED with a silently
 * staled fleet. The scan owner (ServerDiscoveryJob) turns this into the same
 * FAILED + last_scan_error state the host-key and auth failures use; the
 * service itself never writes connection_status.
 *
 * The message carries the command, its exit code, and the first line of the
 * remote stderr — the actual diagnostic the operator needs. `docker ps` /
 * `docker inspect` take no credentials, so nothing here needs redacting
 * (ADR 0001 decision 4 covers the secret-bearing commands only).
 */
class DiscoveryFailedException extends RuntimeException {}
