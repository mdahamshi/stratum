<?php

namespace App\Services\Restore;

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;

/**
 * Force-fails in-flight restore rows that outlived the reap threshold.
 *
 * Two arms, both scoped to one server (via executingOn) and both keyed on
 * `restore.reap_threshold_seconds` — its OWN knob, separate from a live run's
 * wall-clock ceiling, so reaping can be tuned without re-tuning it. Unset, the
 * threshold FOLLOWS `backup.max_run_seconds` at read time — a restore polls
 * through the backup engine, so that key (not a restore-domain one) is the
 * real budget a live run answers to:
 *
 *   - RUNNING rows older than the threshold on `updated_at` (heartbeat age):
 *     the process died mid-run, so nothing will ever close them. A live restore
 *     run must keep its `updated_at` fresh or the RUNNING arm reaps it mid-run.
 *   - QUEUED rows older than the same threshold on `created_at`: a QUEUED row
 *     is never adopted, so it has NO `started_at` — `created_at` is how long it
 *     has sat unpicked, i.e. how long its job has been missing (filtering on
 *     `started_at` would silently match nothing).
 *
 * Reaped rows are flipped FAILED with a note in `error` and are NOT
 * audited: this is a maintenance pass over OTHER runs, not this run's outcome.
 *
 * Call sites — all must reap BEFORE their guard, because each one gates on
 * the same rows the reaper clears:
 *   - `RunRestoreJob::handle()`, before its adoption guard (the in-job arm).
 *   - `RunMigrationJob::handle()`, before its in-flight restore guard.
 *   - The Restore wizard's `serverHasActiveRestore` computed property (via
 *     `Restore::executingOn()`).
 */
class StaleInFlightRestoreReaper
{
    /**
     * Reap every stale RUNNING and QUEUED row for the given server.
     *
     * The scope matches `Restore::executingOn($server)` — both the
     * `target_server_id` case and the null-target `server_id` case.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server): int
    {
        // The reap threshold is deliberately NOT the job timeout, but it tracks
        // the operational budget (`backup.max_run_seconds` — a restore polls
        // through the backup engine, so that is the ceiling a live run answers
        // to) when its own knob is unset. `??` (rather than a config() default
        // argument) is load-bearing: the key EXISTS in config/restore.php with a
        // null value when the env var is unset, and Laravel's Arr::get only
        // falls back to a default when the key is ABSENT — so the 2-arg form
        // reads null here, which Carbon coerces to 0, turning the threshold into
        // `now()` and reaping every in-flight row, including a live run's own.
        $reapThresholdSeconds = config('restore.reap_threshold_seconds')
            ?? config('backup.max_run_seconds', 7200);
        $orphanedThreshold = now()->subSeconds($reapThresholdSeconds);

        // Clean up orphaned RUNNING restores whose heartbeat went stale
        // RUNNING rows key on updated_at (heartbeat age) — the runner must
        // heartbeat on every poll iteration so a live run keeps its age fresh
        // even when started_at is old, and a stale heartbeat means nothing is
        // refreshing it.
        $orphanedRestores = Restore::executingOn($server)
            ->where('status', RestoreStatus::RUNNING)
            ->where('updated_at', '<', $orphanedThreshold)
            ->get();

        foreach ($orphanedRestores as $restore) {
            $restore->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
                'error' => 'orphaned run — process died mid-run; auto-reaped',
            ]);
        }

        // Same sweep, same threshold, same server scope (via executingOn) —
        // a QUEUED row whose job was lost (Horizon restart, queue flush) would
        // otherwise block the server forever: the one-in-flight guard (partial
        // unique index + application checks) refuses while any QUEUED/RUNNING
        // row exists. The threshold is the same knob as the RUNNING arm above —
        // `reap_threshold_seconds`, falling back to the operational budget
        // (`backup.max_run_seconds`) — so both arms always agree on what counts
        // as stranded.
        $staleQueuedRestores = Restore::executingOn($server)
            ->where('status', RestoreStatus::QUEUED)
            ->where('created_at', '<', $orphanedThreshold)
            ->get();

        foreach ($staleQueuedRestores as $restore) {
            $restore->update([
                'status' => RestoreStatus::FAILED,
                'completed_at' => now(),
                'error' => 'queued run never picked up — reaped',
            ]);
        }

        return $orphanedRestores->count() + $staleQueuedRestores->count();
    }
}
