<?php

namespace App\Services\Verification;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;

/**
 * Force-fails in-flight verification run rows that outlived the reap threshold.
 *
 * Two arms, both scoped to one (server, kind) pair and both keyed on
 * `verification.reap_threshold_seconds` — its OWN knob, separate from the
 * runner's job timeout, so reaping can be tuned without re-tuning the live run's
 * wall-clock ceiling. Unset, the threshold FOLLOWS the run timeout at read
 * time, which is exactly the pre-split behavior:
 *
 *   - RUNNING rows older than the threshold on `started_at`: the process died
 *     mid-run, so nothing will ever close them.
 *   - QUEUED rows older than the same threshold on `created_at`: a QUEUED row
 *     is never adopted, so it has NO `started_at` — `created_at` is how long it
 *     has sat unpicked, i.e. how long its job has been missing (filtering on
 *     `started_at` would silently match nothing).
 *
 * Reaped rows are flipped FAILED with a note in `results.error` and are NOT
 * audited: this is a maintenance pass over OTHER runs, not this run's outcome.
 *
 * Call sites — all three must reap, because each one gates on the same rows the
 * reaper clears:
 *   - `RunVerificationJob::handle()`, before its adoption guard (the in-job arm,
 *     mirroring `BackupRunner::run()`).
 *   - `RunVerificationNowJob::handle()` and both `Create*VerificationRunsJob`s,
 *     before their own in-flight / `isDue()` gates. Those gates refuse out here,
 *     so a row left stranded by a lost job would never reach the in-job arm.
 */
class StaleInFlightVerificationReaper
{
    /**
     * Reap every stale RUNNING and QUEUED row for the (server, kind) pair.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server, VerificationRunKind $kind): int
    {
        // The reap threshold is deliberately NOT the job timeout, but it tracks
        // it when unset. `??` (rather than a config() default argument) is load-bearing:
        // the key EXISTS in config/verification.php with a null value when the env var is
        // unset, and Laravel's Arr::get only falls back to a default when the key is
        // ABSENT — so the 2-arg form reads null here, which Carbon coerces to 0,
        // turning the threshold into `now()` and reaping every in-flight row,
        // including a live run's own.
        $reapThresholdSeconds = config('verification.reap_threshold_seconds')
            ?? config('verification.max_run_seconds', 7200);
        $orphanedThreshold = now()->subSeconds($reapThresholdSeconds);

        // Clean up orphaned RUNNING verification runs that exceeded the reap threshold
        $orphanedRuns = VerificationRun::where('server_id', $server->getKey())
            ->where('kind', $kind)
            ->where('status', VerificationRunStatus::RUNNING)
            ->where('started_at', '<', $orphanedThreshold)
            ->get();

        foreach ($orphanedRuns as $run) {
            $results = $run->results ?? [];

            $run->update([
                'status' => VerificationRunStatus::FAILED,
                'completed_at' => now(),
                'results' => array_merge($results, [
                    'error' => 'orphaned run — process died mid-run; auto-reaped',
                ]),
            ]);
        }

        // Same sweep, same threshold, same (server, kind) scope — a
        // QUEUED row whose job was lost (Horizon restart, queue flush) would
        // otherwise block the server forever: the one-in-flight guard refuses
        // while any QUEUED/RUNNING row exists. The threshold is
        // the same knob as the RUNNING arm above — `reap_threshold_seconds`,
        // falling back to the runner's timeout — so both arms always agree on what
        // counts as stranded.
        $staleQueuedRuns = VerificationRun::where('server_id', $server->getKey())
            ->where('kind', $kind)
            ->where('status', VerificationRunStatus::QUEUED)
            ->where('created_at', '<', $orphanedThreshold)
            ->get();

        foreach ($staleQueuedRuns as $run) {
            $results = $run->results ?? [];

            $run->update([
                'status' => VerificationRunStatus::FAILED,
                'completed_at' => now(),
                'results' => array_merge($results, [
                    'error' => 'queued run never picked up — reaped',
                ]),
            ]);
        }

        return $orphanedRuns->count() + $staleQueuedRuns->count();
    }
}
