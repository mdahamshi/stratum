<?php

namespace App\Exceptions;

use App\Data\Deploy\UnresolvedExcludedMount;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Thrown when a deployment contains excluded mounts (SKIP or EXCLUDE policy)
 * that do not have a valid deploy_source_path, or the provided path does not
 * exist on the target server.
 */
class DeploymentExcludedMountsUnresolvedException extends RuntimeException
{
    /**
     * The collection of unresolved mount information.
     *
     * @var Collection<int, UnresolvedExcludedMount>
     */
    protected Collection $unresolvedMounts;

    /**
     * Create a new DeploymentExcludedMountsUnresolvedException instance.
     *
     * @param  Collection<int, UnresolvedExcludedMount>  $unresolvedMounts
     */
    public function __construct(Collection $unresolvedMounts)
    {
        $this->unresolvedMounts = $unresolvedMounts;

        $lines = $unresolvedMounts->map(function (UnresolvedExcludedMount $mount) {
            $hostPath = $mount->hostPath ?? 'N/A';

            return "{$mount->application} ({$mount->mountPath} <- {$hostPath}): {$mount->reason}";
        })->values();

        $message = 'Deployment blocked by unresolved excluded mounts: '.$lines->join('; ');

        parent::__construct($message);
    }

    /**
     * Get the unresolved mounts.
     *
     * @return Collection<int, UnresolvedExcludedMount>
     */
    public function unresolvedMounts(): Collection
    {
        return $this->unresolvedMounts;
    }

    /**
     * Get the count of unresolved mounts.
     */
    public function count(): int
    {
        return $this->unresolvedMounts->count();
    }
}
