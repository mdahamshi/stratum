<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Shared\RemoteTreeSweeper;
use App\Support\OutputLines;
use App\Support\ShellQuote;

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
 * (binds_restore_tree true or null) whose compose project still has containers
 * on the target server, or a COMPLETED restore whose deployment is PENDING or
 * RUNNING. It reuses `RestoreTreeRetention`'s directory-naming convention.
 *
 * Never deletes a tree an in-flight (QUEUED/RUNNING, unexpired) restore
 * references, nor a tree owned by a restore with a SUCCEEDED deployment that
 * still binds the restore tree (binds_restore_tree true or null) and whose
 * binding compose project still has at least one container (running or
 * stopped) on the target server, nor a tree owned by a COMPLETED restore
 * whose deployment is PENDING or RUNNING. A binding tree is released once
 * every one of its binding compose projects has no containers left on the
 * target server. Rule 9: restores are never in-place — the sweeper only ever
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
     * owned by an in-flight restore, a SUCCEEDED deployment that still binds
     * the restore tree (binds_restore_tree true or null) and whose binding
     * compose project still has at least one container (running or stopped) on
     * the target server, or a COMPLETED restore whose deployment is PENDING or
     * RUNNING. A binding tree is released once all of its binding compose
     * projects have no containers left on the target server.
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
                $this->keptByLivingStacks($s),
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

    /**
     * Release a COMPLETED restore's tree only once none of its binding
     * (binds_restore_tree true or null) SUCCEEDED deployments still has a
     * compose project with containers on the target server.
     *
     * For each such restore, every binding SUCCEEDED deployment's compose
     * project is probed with `docker ps -aq --filter
     * label=com.docker.compose.project=<project>` (the `-aq` form counts
     * stopped containers too — a stack that merely stopped keeps its tree;
     * only a fully-removed project releases). The tree is kept while at least
     * one binding project still has containers in any state. When all binding
     * projects are gone, the tree falls out of the keep set.
     *
     * Fail-open: if a probe exits non-zero or throws, the tree is KEPT. A
     * probe failure must never delete a tree, because a transient SSH/docker
     * error would otherwise reap data a live stack still uses.
     *
     * @return list<string>
     */
    private function keptByLivingStacks(Server $server): array
    {
        $restores = Restore::executingOn($server)
            ->where('status', RestoreStatus::COMPLETED)
            ->hasSucceededDeployment()
            ->whereNotNull('target_path')
            ->with('deployments')
            ->get();

        $kept = [];

        foreach ($restores as $restore) {
            $bindingDeployments = $restore->deployments
                ->filter(fn ($deployment) => $deployment->status === DeploymentStatus::SUCCEEDED
                    && $deployment->binds_restore_tree !== false);

            $keep = false;

            foreach ($bindingDeployments as $deployment) {
                try {
                    $result = $this->executor->execute(
                        $server,
                        'docker ps -aq --filter label=com.docker.compose.project='.ShellQuote::quote($deployment->project)
                    );
                } catch (\Throwable $e) {
                    // Fail-open: a probe that throws must never delete a tree.
                    $keep = true;

                    continue;
                }

                if ($result->exitCode !== 0) {
                    // Fail-open: a non-zero probe exit keeps the tree.
                    $keep = true;

                    continue;
                }

                if (OutputLines::nonEmpty($result->stdout) !== []) {
                    // Any container (running or stopped) keeps the tree.
                    $keep = true;
                }
            }

            if ($keep) {
                $kept[] = rtrim($restore->target_path, '/');
            }
        }

        return array_values(array_unique($kept));
    }
}
