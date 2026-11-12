<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\RestoreTreeKind;
use App\Models\Server;
use App\Services\Shared\RootTree;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The single retention policy for the trees Stratum writes onto a host, and the
 * single way it removes one.
 *
 * Two runners materialise a full copy of a snapshot under `restore.base_dir`:
 * a verified restore test (RestoreTestRunner, whose scratch tree is reaped by
 * ScratchRetentionSweeper) and a restore run (RestoreRunner, whose target is
 * the user's data). Both decide here and both remove through here, so the
 * window is read in one place and a tree is torn down the same way on every
 * terminal path.
 *
 * The window is `restore.scratch_failed_retention_days` (16i) — one knob, no
 * second policy. What it means depends on what the tree IS:
 *
 * - A PASSED verified restore test keeps nothing: the data is proven restorable
 *   and the host is left as it was found.
 * - A FAILED verified restore test keeps its scratch tree for the window, so
 *   the failure stays inspectable; the sweeper reaps it once it ages out.
 * - A FAILED restore keeps nothing. Its target is a partial copy of a whole
 *   snapshot that can never be delivered — not evidence, and a full-snapshot
 *   disk leak if it stays — so it goes the moment the run fails, whatever the
 *   window is set to.
 * - A COMPLETED restore keeps its target: that tree IS the delivered data.
 */
final class RestoreTreeRetention
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ?RootTree $rootTree = null,
    ) {
        $this->rootTree ??= new RootTree($this->executor);
    }

    /**
     * Tear a tree down unless the retention policy says it is still wanted.
     *
     * Safe on every terminal path: rm -rf of a directory that was never
     * created is a no-op, and a dead session cannot be reported here.
     */
    public function tearDown(Server $server, string $path, RestoreTreeKind $kind, bool $succeeded): void
    {
        if ($this->shouldRetain($kind, $succeeded)) {
            return;
        }

        try {
            $removed = $this->rootTree->remove($server, $path);

            if (! $removed) {
                Log::warning('restore tree removal failed', ['path' => $path, 'kind' => $kind->value]);
            }
        } catch (\Throwable) {
            // The session is usually the reason the removal fails, and the
            // run's result row is already written — a teardown problem must
            // not mask the outcome it cleans up after. A scratch tree that
            // survives still ages out through the retention sweep; a restore
            // target is only ever reported through the FAILED row.
            Log::warning('restore tree removal failed', ['path' => $path, 'kind' => $kind->value]);
        }
    }

    /**
     * True when a tree of this kind is still wanted after the run finished.
     *
     * A PASSED run means opposite things per kind, which is why the kind — not
     * the outcome alone — decides:
     *
     * - Scratch test: PASSED is proof, not evidence. Nothing to inspect, so
     *   the tree goes; FAILED keeps it while the window is open.
     * - Restore target: COMPLETED is the user's delivered data and stays.
     *   FAILED is a partial tree that can never be delivered — it goes whatever
     *   the window says.
     */
    public function shouldRetain(RestoreTreeKind $kind, bool $succeeded): bool
    {
        return match ($kind) {
            RestoreTreeKind::SCRATCH_TEST => ! $succeeded && $this->retentionDays() > 0,
            RestoreTreeKind::RESTORE_TARGET => $succeeded,
        };
    }

    /**
     * Days a FAILED run's tree may be kept for inspection.
     *
     * The one read of the one knob. A non-positive window keeps nothing, so a
     * misconfigured value degrades to "delete on every outcome" rather than to
     * an unbounded leak.
     */
    public function retentionDays(): int
    {
        return (int) Config::get('restore.scratch_failed_retention_days', 7);
    }

    /**
     * Remove a tree at the user's explicit request, bypassing the retention
     * policy. Used by the "Free up space" affordance for COMPLETED restore
     * trees, which the policy otherwise keeps forever. Goes through the same
     * sanctioned RootTree removal path as every other teardown.
     */
    public function remove(Server $server, string $path): bool
    {
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return false;
        }

        try {
            $removed = $this->rootTree->remove($server, $path);

            if (! $removed) {
                Log::warning('restore tree removal failed', ['path' => $path, 'kind' => 'user_requested']);
            }

            return $removed;
        } catch (\Throwable) {
            Log::warning('restore tree removal failed', ['path' => $path, 'kind' => 'user_requested']);

            return false;
        }
    }
}
