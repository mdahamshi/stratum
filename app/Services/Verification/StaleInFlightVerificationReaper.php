<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Reaping\InFlightReaper;
use App\Support\OutputLines;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Log;

/**
 * Verification-domain invocation of the shared {@see InFlightReaper}.
 *
 * Scope: one (server, kind) pair (ADR 0001's verification port). Both arms
 * key the reap threshold on `verification.reap_threshold_seconds` — its OWN knob,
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
 *
 * Since task-864, reaping also tears down each reaped run's scratch stack —
 * containers by the `com.stratum.managed`/`com.stratum.run` labels, volumes and
 * networks by the `stratum-verify-<server>-<run>-` name prefix. An orphaned run
 * dies before `StackRestoreTester`'s `finally` (`down -v --remove-orphans`)
 * ever runs, so without this its stack leaks until someone cleans the host by
 * hand. The teardown is strictly best-effort — it never fails the reap — and it
 * never touches the scratch TREE, which the retention window owns
 * ({@see ScratchRetentionSweeper}, which issues the same teardown for the trees
 * it reaps).
 */
class StaleInFlightVerificationReaper
{
    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly InFlightReaper $reaper = new InFlightReaper,
    ) {}

    /**
     * Reap every stale RUNNING and QUEUED row for the (server, kind) pair,
     * then best-effort tear down each reaped run's scratch stack.
     *
     * @return int The number of rows flipped to FAILED
     */
    public function reap(Server $server, VerificationRunKind $kind): int
    {
        // Capture BEFORE the reap: the shared reap force-fails these rows,
        // after which they no longer match either staleness arm, so the
        // stacks to tear down must be read first. The capture mirrors the
        // strings handed to the shared reap below (same scope, same arms,
        // same threshold resolution) so the torn-down stacks are exactly
        // the reaped runs'.
        $staleRunIds = $this->captureStaleRunIds($server, $kind);

        $reaped = $this->reaper->reap(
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

        foreach ($staleRunIds as $runId) {
            // Best-effort, never a reason to fail the reap — the rows are
            // already flipped, and the next reap pass or the retention
            // sweeper retries the cleanup. A teardown that reports the host
            // unreachable stops the loop: every remaining command would
            // only burn a fresh connect timeout against the same dead host.
            if (! $this->tearDownScratchStack($server, $runId)) {
                break;
            }
        }

        return $reaped;
    }

    /**
     * Best-effort removal of one run's orphaned scratch stack.
     *
     * Scope: containers, volumes and networks ONLY — never the scratch tree,
     * which belongs to the retention window (`restore.scratch_failed_retention_days`,
     * enforced by {@see ScratchRetentionSweeper}); a failed run's tree stays
     * inspectable as the evidence of its failure. Containers are found by the
     * labels every verification service and scratch container carries; volumes
     * and networks by the run-scoped `stratum-verify-<server>-<run>-` prefix
     * of the compose project slug.
     *
     * Shared with {@see ScratchRetentionSweeper}, which issues the same
     * teardown for the trees it reaps — this class owns the protocol because
     * the sweeper's teardown is the reaper's, not a second copy of it.
     *
     * @return bool False when the host was unreachable — the caller should
     *              stop tearing down further runs for this server, since
     *              every remaining command would only burn a fresh connect
     *              timeout against the same dead host.
     */
    public function tearDownScratchStack(Server $server, int $runId): bool
    {
        $serverId = $server->getKey();

        return $this->removeListed(
            $server,
            "docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$runId}",
            'docker rm -f',
        ) && $this->removeListed(
            $server,
            "docker volume ls -q --filter name=stratum-verify-{$serverId}-{$runId}-",
            'docker volume rm',
        ) && $this->removeListed(
            $server,
            "docker network ls -q --filter name=stratum-verify-{$serverId}-{$runId}-",
            'docker network rm',
        );
    }

    /**
     * Run a docker listing; when it reports anything, remove what it listed.
     *
     * Best-effort: a failed command is logged and skipped, never propagated —
     * the callers are maintenance passes (reap, sweep), not this run's
     * outcome. A connection-level failure returns false instead, so the
     * caller can stop early instead of re-attempting a dead host.
     *
     * @param  string  $removeCommand  The removal command the listed names are appended to
     */
    private function removeListed(Server $server, string $listCommand, string $removeCommand): bool
    {
        try {
            $listed = OutputLines::nonEmpty($this->executor->execute($server, $listCommand)->stdout);

            if ($listed !== []) {
                $this->executor->execute($server, $removeCommand.' '.ShellQuote::paths($listed));
            }

            return true;
        } catch (ConnectionException|TimeoutException) {
            Log::warning('verification scratch stack teardown: host unreachable', [
                'command' => $listCommand,
            ]);

            return false;
        } catch (\Throwable $e) {
            Log::warning('verification scratch stack teardown failed', [
                'command' => $listCommand,
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * The stale rows about to be reaped, read BEFORE the reap flips them.
     *
     * Both arms and the threshold resolution mirror the strings handed to
     * {@see InFlightReaper::reap()} verbatim — RUNNING keys on the `updated_at`
     * heartbeat, QUEUED on `created_at` — so the stacks torn down after the
     * flip are exactly the stacks of the runs just reaped.
     *
     * @return list<int>
     */
    private function captureStaleRunIds(Server $server, VerificationRunKind $kind): array
    {
        $threshold = now()->subSeconds(
            config('verification.reap_threshold_seconds') ?? config('verification.max_run_seconds', 7200),
        );

        $staleRunning = VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', $kind)
            ->where('status', VerificationRunStatus::RUNNING)
            ->where('updated_at', '<', $threshold)
            ->pluck('id');

        $staleQueued = VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', $kind)
            ->where('status', VerificationRunStatus::QUEUED)
            ->where('created_at', '<', $threshold)
            ->pluck('id');

        return array_values(array_map(
            fn (mixed $id): int => (int) $id,
            $staleRunning->merge($staleQueued)->all(),
        ));
    }
}
