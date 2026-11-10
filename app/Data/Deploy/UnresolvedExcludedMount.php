<?php

namespace App\Data\Deploy;

/**
 * Represents an unresolved excluded mount in a deployment.
 */
final class UnresolvedExcludedMount
{
    public function __construct(
        public readonly string $application,
        public readonly string $mountPath,
        public readonly ?string $hostPath,
        public readonly string $reason,
    ) {}
}
