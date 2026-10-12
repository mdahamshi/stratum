<?php

namespace App\Services\Verification;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Reaping\InFlightReaper;

/**
 * Verification-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one (server, kind) pair (ADR 0001's verification port). Both arms key
 * the reap threshold on `verification.reap_threshold_seconds` — its OWN knob,
 * separate from the runner's job timeout. Unset, the threshold FOLLOWS
 * `verification.max_run_seconds` at read time, which is exactly the pre-split
 * behavior.
 *
 * The RUNNING arm keys on `updated_at` heartbeat age, matching backup and restore
 * (AUD-04-04): the earlier `started_at` arm was the recorded drift between the
 * three reapers, so a live multi-hour verification was reaped as a function of
 * wall-clock age rather than the absence of a heartbeat. The QUEUED arm keys on
 * `created_at` — a queued row has no heartbeat at all.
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
    public function __construct(
        private readonly InFlightReaper $reaper = new InFlightReaper,
    ) {}

    /**
     * Reap every stale RUNNING and QUEUED row for the (server, kind) pair.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server, VerificationRunKind $kind): int
    {
        return $this->reaper->reap(
            scope: fn () => VerificationRun::query()
                ->where('server_id', $server->getKey())
                ->where('kind', $kind),
            runningStatus: VerificationRunStatus::RUNNING,
            queuedStatus: VerificationRunStatus::QUEUED,
            failedStatus: VerificationRunStatus::FAILED,
            heartbeatColumn: 'updated_at',
            errorField: 'results',
            errorFieldHoldsJson: true,
            thresholdKey: 'verification.reap_threshold_seconds',
            fallbackKey: 'verification.max_run_seconds',
        );
    }
}
