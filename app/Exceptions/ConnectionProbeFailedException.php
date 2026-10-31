<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The host scan could not read a usable mount table from `findmnt -J`.
 *
 * Raised by ConnectionProbe when `findmnt -J` either exits non-zero or
 * produces an empty filesystems array: shared mounts (NFS/CIFS/etc.) can no
 * longer be detected, so continuing would silently classify shared storage as
 * local. The probe fails closed instead.
 */
class ConnectionProbeFailedException extends RuntimeException {}
