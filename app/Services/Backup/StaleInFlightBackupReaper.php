<?php

namespace App\Services\Backup;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;

/**
 * Force-fails in-flight backup rows that outlived the reap threshold (D6).
 *
 * Two arms, both scoped to one (server, destination) pair and both keyed on
 * `backup.reap_threshold_seconds` — its OWN knob, separate from the poll budget
 * `ResticWrapper`/`DatabaseDumpEngine` read, so reaping can be tuned without
 * re-tuning (or starving) the live run's wall-clock ceiling. Unset, the
 * threshold FOLLOWS `backup.max_run_seconds` at read time, which is exactly the
 * pre-split behavior:
 *
 *   - RUNNING rows older than the threshold on `updated_at` (heartbeat age):
 *     the process died mid-poll, so nothing will ever close them. Every poll
 *     loop a live run drives touches `updated_at` on each iteration, written
 *     before the round trip so a dropped SSH session is retried without going
 *     dark — `DatabaseDumpEngine`'s dump poll, and `ResticWrapper`'s init probe,
 *     init, backup and snapshots polls — so a live multi-hour initial backup
 *     that respects every phase budget keeps its age fresh and is not reaped.
 *   - QUEUED rows older than the same threshold on `created_at`: a QUEUED row
 *     is never adopted, so it has NO `started_at` — `created_at` is how long it
 *     has sat unpicked, i.e. how long its job has been missing (filtering on
 *     `started_at` would silently match nothing).
 *
 * Reaped rows are flipped FAILED with a note in `manifest.error` and are NOT
 * audited: this is a maintenance pass over OTHER runs, not this run's outcome.
 *
 * `BackupRunner::run()` calls this immediately before its one-in-flight guard —
 * reaping after the guard would let a stranded row refuse the very run that
 * could clear it.
 */
class StaleInFlightBackupReaper
{
    /**
     * Reap every stale RUNNING and QUEUED row for the (server, destination) pair.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server, BackupDestination $destination): int
    {
        // The reap threshold is deliberately NOT the poll budget, but it tracks it
        // when unset. `??` (rather than a config() default argument) is load-bearing:
        // the key EXISTS in config/backup.php with a null value when the env var is
        // unset, and Laravel's Arr::get only falls back to a default when the key is
        // ABSENT — so the 2-arg form reads null here, which Carbon coerces to 0,
        // turning the threshold into `now()` and reaping every in-flight row,
        // including a live run's own.
        $reapThresholdSeconds = config('backup.reap_threshold_seconds')
            ?? config('backup.max_run_seconds', 7200);
        $orphanedThreshold = now()->subSeconds($reapThresholdSeconds);

        // Clean up orphaned RUNNING backups whose heartbeat went stale
        // RUNNING rows key on updated_at (heartbeat age) — the runner heartbeats
        // on every poll iteration, so a live run keeps its age fresh even when
        // started_at is old, and a stale heartbeat means nothing is refreshing it.
        $orphanedBackups = Backup::where('server_id', $server->getKey())
            ->where('destination_id', $destination->getKey())
            ->where('status', BackupStatus::RUNNING)
            ->where('updated_at', '<', $orphanedThreshold)
            ->get();

        foreach ($orphanedBackups as $backup) {
            $manifest = $backup->manifest ?? [];

            $backup->update([
                'status' => BackupStatus::FAILED,
                'completed_at' => now(),
                'manifest' => array_merge($manifest, [
                    'error' => 'orphaned run — process died mid-poll; auto-reaped',
                ]),
            ]);
        }

        // D6: same sweep, same threshold, same (server, destination) scope — a
        // QUEUED row whose job was lost (Horizon restart, queue flush) would
        // otherwise block the plan forever: the one-in-flight guard refuses
        // while any QUEUED/RUNNING row exists and CreateBackupJob's
        // once-per-day guard counts a QUEUED row created today. The threshold is
        // the same knob as the RUNNING arm above — `reap_threshold_seconds`,
        // falling back to the poll budget — so both arms always agree on what
        // counts as stranded.
        $staleQueuedBackups = Backup::where('server_id', $server->getKey())
            ->where('destination_id', $destination->getKey())
            ->where('status', BackupStatus::QUEUED)
            ->where('created_at', '<', $orphanedThreshold)
            ->get();

        foreach ($staleQueuedBackups as $backup) {
            $manifest = $backup->manifest ?? [];

            $backup->update([
                'status' => BackupStatus::FAILED,
                'completed_at' => now(),
                'manifest' => array_merge($manifest, [
                    'error' => 'queued run never picked up — reaped',
                ]),
            ]);
        }

        return $orphanedBackups->count() + $staleQueuedBackups->count();
    }
}
