<?php

namespace App\Services\Restore;

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Reaping\InFlightReaper;

/**
 * Restore-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one server, via `Restore::executingOn()` — both the `target_server_id`
 * case and the null-target `server_id` case. Both arms key the reap threshold on
 * `restore.reap_threshold_seconds`; unset, it FOLLOWS `backup.max_run_seconds` at
 * read time — a restore polls through the backup engine, so that key (not a
 * restore-domain one) is the real budget a live run answers to. The RUNNING arm
 * keys on heartbeat age (`updated_at`); the QUEUED arm on `created_at`.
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
    public function __construct(
        private readonly InFlightReaper $reaper = new InFlightReaper,
    ) {}

    /**
     * Reap every stale RUNNING and QUEUED row for the given server.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server): int
    {
        return $this->reaper->reap(
            scope: fn () => Restore::query()->executingOn($server),
            runningStatus: RestoreStatus::RUNNING,
            queuedStatus: RestoreStatus::QUEUED,
            failedStatus: RestoreStatus::FAILED,
            heartbeatColumn: 'updated_at',
            errorField: 'error',
            errorFieldHoldsJson: false,
            thresholdKey: 'restore.reap_threshold_seconds',
            fallbackKey: 'backup.max_run_seconds',
        );
    }
}
