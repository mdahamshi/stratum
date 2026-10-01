<?php

namespace App\Services\Backup;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;

/**
 * Force-fails in-flight backup rows that outlived the poll budget (D6).
 *
 * Two arms, both scoped to one (server, destination) pair and both keyed on
 * `backup.max_run_seconds` — the same knob as the poll budget, so raising the
 * budget never reaps a live slow run:
 *
 *   - RUNNING rows older than the threshold on `started_at`: the process died
 *     mid-poll, so nothing will ever close them.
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
        $maxRunSeconds = config('backup.max_run_seconds', 7200);
        $orphanedThreshold = now()->subSeconds($maxRunSeconds);

        // Clean up orphaned RUNNING backups that exceeded max_run_seconds
        $orphanedBackups = Backup::where('server_id', $server->getKey())
            ->where('destination_id', $destination->getKey())
            ->where('status', BackupStatus::RUNNING)
            ->where('started_at', '<', $orphanedThreshold)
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
        // once-per-day guard counts a QUEUED row created today. The threshold
        // rides the same poll-budget knob as the RUNNING arm above, so raising
        // the budget never reaps a live slow run.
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
