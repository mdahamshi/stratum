<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use Illuminate\Support\Facades\Config;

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
        private readonly ?RemoteContainerProbe $probe = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function listDirectory(Server $server, string $snapshotId, string $dir, array $env): array
    {
        return (new ResticWrapper($this->executor, $this->probe))
            ->listDirectory($server, $snapshotId, $dir, $env, true);
    }

    /**
     * {@inheritDoc}
     */
    public function snapshotRoots(Server $server, string $snapshotId, array $env): array
    {
        $timeoutSeconds = (int) Config::get('restore.browse_timeout_seconds');
        $pollIntervalMs = (int) Config::get('restore.browse_poll_interval_ms');
        $pollOptions = new PollOptions(
            maxRunSeconds: $timeoutSeconds,
            pollIntervalMs: $pollIntervalMs,
            heartbeat: null,
        );

        return (new ResticWrapper($this->executor, $this->probe))
            ->snapshotPaths($server, $snapshotId, $env, null, $pollOptions, true);
    }
}
