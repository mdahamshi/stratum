<?php

namespace App\Services\Backup;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Services\Reaping\InFlightReaper;

/**
 * Backup-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one (server, destination) pair. Both arms key the reap threshold on
 * `backup.reap_threshold_seconds` — its OWN knob, separate from the poll budget
 * `ResticWrapper`/`DatabaseDumpEngine` read, so reaping can be tuned without
 * re-tuning (or starving) the live run's wall-clock ceiling. Unset, the threshold
 * FOLLOWS `backup.max_run_seconds` at read time, which is exactly the pre-split
 * behavior. The RUNNING arm keys on heartbeat age (`updated_at`, refreshed on
 * every poll iteration before its round trip); the QUEUED arm on `created_at`.
 *
 * `BackupRunner::run()` and `DuePlanScheduler` call this immediately before their
 * one-in-flight guard — reaping after the guard would let a stranded row refuse
 * the very run that could clear it.
 */
class StaleInFlightBackupReaper
{
    /**
     * The backup domain's RUNNING note ("mid-poll": the backup runner dies in a
     * docker-inspect poll loop), kept distinct from the shared default so the
     * message never drifts as that text is tuned elsewhere.
     */
    private const RUNNING_NOTE = 'orphaned run — process died mid-poll; auto-reaped';

    public function __construct(
        private readonly InFlightReaper $reaper = new InFlightReaper,
    ) {}

    /**
     * Reap every stale RUNNING and QUEUED row for the (server, destination) pair.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server, BackupRepository|BackupDestination $repositoryOrDestination): int
    {
        if ($repositoryOrDestination instanceof BackupDestination) {
            $repository = BackupRepository::firstOrCreate(
                ['backup_destination_id' => $repositoryOrDestination->getKey(), 'server_id' => $server->getKey()],
                ['path' => 'server-'.$server->getKey(), 'repository_password' => 'password', 'keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12]
            );
        } else {
            $repository = $repositoryOrDestination;
        }

        return $this->reaper->reap(
            scope: fn () => Backup::query()
                ->where('server_id', $server->getKey())
                ->where('repository_id', $repository->getKey()),
            runningStatus: BackupStatus::RUNNING,
            queuedStatus: BackupStatus::QUEUED,
            failedStatus: BackupStatus::FAILED,
            heartbeatColumn: 'updated_at',
            errorField: 'manifest',
            errorFieldHoldsJson: true,
            thresholdKey: 'backup.reap_threshold_seconds',
            fallbackKey: 'backup.max_run_seconds',
            runningNote: self::RUNNING_NOTE,
        );
    }
}
