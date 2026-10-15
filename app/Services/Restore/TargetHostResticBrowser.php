<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;

/**
 * SnapshotBrowser implementation that delegates to the existing ResticWrapper
 * running restic in a throwaway Docker container on the target host.
 *
 * Behavior is identical to the pre-seam FileBrowser inline calls.
 */
final class TargetHostResticBrowser implements SnapshotBrowser
{
    public function __construct(
        private readonly ServerExecutor $executor,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function listDirectory(Server $server, string $snapshotId, string $dir, array $env): array
    {
        return (new ResticWrapper($this->executor))
            ->listDirectory($server, $snapshotId, $dir, $env);
    }

    /**
     * {@inheritDoc}
     */
    public function snapshotRoots(Server $server, string $snapshotId, array $env): array
    {
        return (new ResticWrapper($this->executor))
            ->snapshotPaths($server, $snapshotId, $env);
    }
}
