<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by StackRestoreTester when a locally built image on the source host no
 * longer matches the backup-time image id recorded in the manifest.
 */
class BuiltImageFidelityException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct($reason);
    }
}
