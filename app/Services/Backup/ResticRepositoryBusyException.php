<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * Thrown when restic cannot acquire the repository lock because another
 * process is already holding it.
 *
 * This wraps restic's "unable to create lock in backend: lock on backend
 * already exists" (and similar) errors so callers can catch this specific
 * condition without parsing error strings.
 */
class ResticRepositoryBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Restic repository is busy: another operation is holding the lock. Please wait and retry.');
    }
}
