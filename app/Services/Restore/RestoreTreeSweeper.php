<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Shared\RemoteTreeSweeper;

/**
 * Reaps restore target trees that have outlived their retention window and are
 * not referenced by any in-flight (QUEUED/RUNNING, unexpired) restore.
 *
 * Two runners materialise full snapshot copies under `restore.base_dir` per
 * server: a verified restore test (whose scratch tree is reaped by
 * `ScratchRetentionSweeper`) and a restore run (whose target is the user's
 * data). A dead worker leaks the partial tree — `RestoreTreeRetention::tearDown()`
 * only runs on paths the surviving run knows about.
 *
 * This sweeper walks `base_dir/{server}` remotely through `ServerExecutor`
 * (AGENTS.md rule 1 — no direct SSH anywhere else), deleting trees older than
 * `RestoreTreeRetention::retentionDays()` that are NOT owned by an in-flight
 * restore, a SUCCEEDED deployment that still binds the restore tree
 * (binds_restore_tree true or null), or a COMPLETED restore whose deployment
 * is PENDING or RUNNING. It reuses `RestoreTreeRetention`'s
 * directory-naming convention.
 *
 * Never deletes a tree an in-flight (QUEUED/RUNNING, unexpired) restore
 * references, nor a tree owned by a restore with a SUCCEEDED deployment that
 * still binds the restore tree (binds_restore_tree true or null), nor a tree
 * owned by a COMPLETED restore whose deployment is PENDING or RUNNING.
 * Rule 9: restores are never in-place — the sweeper only ever
 * touches trees under `restore.base_dir`.
 *
 * Wired to a recurring trigger alongside existing scheduled jobs (see
 * `CleanupOldBackupsJob` scheduling pattern).
 */
class RestoreTreeSweeper
{
    public function __construct(
        protected ServerExecutor $executor,
        protected RestoreTreeRetention $retention,
    ) {}

    /**
     * Remove expired restore target trees for the given server that are not
     * owned by an in-flight restore, a SUCCEEDED deployment that still
     * binds the restore tree (binds_restore_tree true or null), or a
     * COMPLETED restore whose deployment is PENDING or RUNNING.
     *
     * @return list<string> The tree paths removed, in the order `find` reported them.
     */
    public function sweep(Server $server): array
    {
        $shared = new RemoteTreeSweeper(
            executor: $this->executor,
            rootResolver: fn (Server $s) => rtrim(
                (config('restore.base_dir', '/var/tmp/stratum/restores'))."/{$s->getKey()}",
                '/'
            ),
            retentionDaysResolver: fn () => $this->retention->retentionDays(),
            keepPredicate: fn (Server $s) => array_values(array_merge(
                Restore::executingOn($s)
                    ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
                    ->whereNotNull('target_path')
                    ->pluck('target_path')
                    ->map(fn (string $path) => rtrim($path, '/'))
                    ->all(),
                Restore::executingOn($s)
                    ->where('status', RestoreStatus::COMPLETED)
                    ->hasSucceededDeployment()
                    ->whereNotNull('target_path')
                    ->pluck('target_path')
                    ->map(fn (string $path) => rtrim($path, '/'))
                    ->all(),
                Restore::executingOn($s)
                    ->where('status', RestoreStatus::COMPLETED)
                    ->whereHas('deployments', function ($q) {
                        $q->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]);
                    })
                    ->whereNotNull('target_path')
                    ->pluck('target_path')
                    ->map(fn (string $path) => rtrim($path, '/'))
                    ->all(),
            )),
        );

        return $shared->sweep($server);
    }
}
