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
 * The sweep is scoped to one server's scratch root, so it is cheap enough to run
 * alongside a verification for the same host. `find` does the age arithmetic on
 * the host; the path list is validated here before anything is removed.
 */
class ScratchRetentionSweeper
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ?RootTree $rootTree = null,
    ) {
        $this->rootTree ??= new RootTree($this->executor);
    }

    /**
     * Remove the direct children of the scratch root that are older than the
     * retention window.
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

        return $shared->sweep($server, $root, $retentionDays);
    }
}
