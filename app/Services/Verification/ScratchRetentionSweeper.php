<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RemoteTreeSweeper;
use App\Services\Shared\RootTree;
use Illuminate\Support\Facades\Config;

/**
 * Reaps scratch restore-test trees that have outlived their retention window.
 *
 * A verified restore test deletes its scratch tree when it passes, and keeps it
 * for `restore.scratch_failed_retention_days` when it fails so the failure stays
 * inspectable (a partially restored tree is the evidence). This is the other
 * half of that policy: the tree a failed run left behind — or the one a killed
 * process left behind — is removed once it ages out, so retention cannot become
 * an unbounded disk leak.
 *
 * Since task-864, removing a tree also stops whatever scratch STACK it left
 * behind (containers, volumes, networks — the same best-effort teardown the
 * stale-run reaper applies to the runs it fails). A reaped tree's stack
 * outlives its run whenever the run was orphaned mid-flight, and the tree's
 * own removal is the last reliable moment to clean it up.
 *
 * The sweep is scoped to one server's scratch root, so it is cheap enough to run
 * alongside a verification for the same host. `find` does the age arithmetic on
 * the host; the path list is validated here before anything is removed.
 */
class ScratchRetentionSweeper
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ?RootTree $rootTree = null,
        protected ?StaleInFlightVerificationReaper $reaper = null,
    ) {
        $this->rootTree ??= new RootTree($this->executor);
        $this->reaper ??= new StaleInFlightVerificationReaper($this->executor);
    }

    /**
     * Remove the direct children of the scratch root that are older than the
     * retention window, then best-effort tear down the scratch stack each
     * removed tree left behind.
     *
     * @param  int|null  $retentionDays  Overrides `restore.scratch_failed_retention_days`.
     *                                   0 (or a non-positive window) disables the sweep.
     * @return list<string> The tree paths removed, in the order `find` reported them.
     */
    public function sweep(Server $server, string $root, ?int $retentionDays = null): array
    {
        $shared = new RemoteTreeSweeper(
            executor: $this->executor,
            // Root is provided per-call; the resolver is a no-op since we override
            rootResolver: fn (Server $s) => '',
            retentionDaysResolver: fn () => (int) Config::get('restore.scratch_failed_retention_days', 7),
            // Scratch trees have no in-flight keep-predicate
            keepPredicate: fn (Server $s) => [],
            rootTree: $this->rootTree,
        );

        $removed = $shared->sweep($server, $root, $retentionDays);

        foreach ($removed as $path) {
            // The tree is gone; whatever stack it left behind goes with it.
            // The run id is the tree's basename (scratch-test/<server id>/<run
            // id>) — `find` output is untrusted, so a basename that is not a
            // numeric run id is skipped rather than interpolated into a
            // docker command.
            $runId = basename($path);

            if (! ctype_digit($runId)) {
                continue;
            }

            // Best-effort, never a reason to fail the sweep — and a teardown
            // that reports the host unreachable stops the loop: every
            // remaining tree's commands would only burn a fresh connect
            // timeout against the same dead host.
            if (! $this->reaper->tearDownScratchStack($server, (int) $runId)) {
                break;
            }
        }

        return $removed;
    }
}
