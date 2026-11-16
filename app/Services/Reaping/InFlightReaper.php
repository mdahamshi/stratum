<?php

namespace App\Services\Reaping;

use App\Enums\CompletedAtStamp;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The one orphan-row sweep shared by every in-flight pipeline.
 *
 * Backup, restore and verification each own a row that must be force-failed when
 * its worker disappears: a RUNNING row whose heartbeat went stale (the process
 * died mid-run) or a QUEUED row whose job was never picked up (Horizon restart,
 * queue flush). The three sweeps were once three near-identical classes, and the
 * copies had already drifted — the verification RUNNING arm keyed staleness on
 * `started_at` while backup/restore keyed on the `updated_at` heartbeat, so a
 * live multi-hour verification could be force-failed mid-run while the other two
 * pipelines reaped on the same "absence of heartbeat" rule (AUD-04-04).
 *
 * The domain supplies only what genuinely differs:
 *
 *   - the model class and a scope closure (backup/restore: server, or
 *     server+destination; verification: server+kind) — the per-domain scope keys
 *     are preserved, never widened;
 *   - the status enum pair (`RUNNING`/`QUEUED` -> `FAILED`) — the enums are read
 *     as pure casts, no domain logic in this class;
 *   - the HEARTBEAT column the RUNNING arm keys on. Every caller passes
 *     `updated_at`: the column a live runner refreshes on each poll iteration, so
 *     a live run keeps its age fresh and a stale heartbeat means nothing is
 *     refreshing it;
 *   - the error field that carries the note (`manifest`, `results` — JSON merged
 *     under an `error` key — or a plain `error` string column);
 *   - the reap-threshold config key and its optional fallback key/default
 *     (fallbackKey is optional — see the threshold paragraph below);
 *   - the completed_at stamp mode (`$completedAtMode`) — CompletedAtStamp::OriginalStart (default)
 *     carries the row's original start time, CompletedAtStamp::Now stamps the reap moment (deploy
 *     domain only);
 *   - extra attributes merged into the single failure write (`$extraAttributes`),
 *     e.g. deploy's phase/log_tail clearing.
 *
 * Both arms share one threshold, resolved at read time. The `??` fallback (never
 * a two-argument `config(key, default)` on the threshold key) is load-bearing: the
 * reap key EXISTS in config with a null value when its env var is unset, and
 * Laravel's Arr::get only falls back to a default for an ABSENT key — so the
 * two-argument form reads `null`, which Carbon coerces to 0, collapsing the
 * threshold to `now()` and reaping every in-flight row, a live run's own
 * included. `$fallbackKey` is optional: when omitted, the threshold key itself
 * must resolve to a value or `$fallbackDefault` applies — never a catastrophic 0.
 *
 * The QUEUED arm keys on a liveness column (`$queuedColumn`): a queued row that
 * nobody touches keeps `updated_at` ≈ `created_at`, so abandoned-row semantics
 * hold on the default `created_at`. But a pipeline that deliberately keeps a row
 * QUEUED for a long stretch (the migration's pre-created restore row during the
 * backup phase) heartbeats it, and the arm must read liveness, not creation age —
 * otherwise a live migration's queued row gets reaped mid-backup. Callers that
 * have no such heartbeat (backup, verification) keep the default `created_at`.
 *
 * Reaped rows are NOT audited: this is a maintenance pass over OTHER runs, not
 * this run's outcome.
 *
 * @property-read string $status
 * @property-read Carbon|null $created_at
 * @property-read Carbon|null $started_at
 * @property-read Carbon|null $updated_at
 */
class InFlightReaper
{
    private const DEFAULT_RUNNING_NOTE = 'orphaned run — process died mid-run; auto-reaped';

    private const DEFAULT_QUEUED_NOTE = 'queued run never picked up — reaped';

    /**
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $scope  Builds the domain-scoped base query (server, or server+destination, or server+kind)
     * @param  string  $heartbeatColumn  Column the RUNNING arm keys staleness on (the runner's heartbeat)
     * @param  string  $errorField  Column the note is written to
     * @param  bool  $errorFieldHoldsJson  Whether $errorField is a JSON array merged under an `error` key
     * @param  string  $runningNote  The domain's note for a reaped RUNNING row
     * @param  string  $queuedNote  The domain's note for a reaped QUEUED row
     * @param  string  $queuedColumn  Column the QUEUED arm keys staleness on (liveness)
     * @param  CompletedAtStamp  $completedAtMode  How `completed_at` is stamped: CompletedAtStamp::OriginalStart (default) carries the row's original start time so cadence windows and displays read reaped rows truthfully; CompletedAtStamp::Now stamps the reap moment (deploy domain only, to match MigrationDeployer-failed rows)
     * @param  array<string, mixed>  $extraAttributes  Additional attributes merged into the single failure write (e.g. deploy's phase/log_tail clearing). Engine-owned keys ('status', 'completed_at', and $errorField) are stripped before the merge and cannot be overridden by a caller.
     * @return EloquentCollection<int, Model> The rows flipped to FAILED, RUNNING arm first then QUEUED arm
     */
    public function reapRows(
        Closure $scope,
        BackedEnum $runningStatus,
        BackedEnum $queuedStatus,
        BackedEnum $failedStatus,
        string $heartbeatColumn,
        string $errorField,
        bool $errorFieldHoldsJson,
        string $thresholdKey,
        ?string $fallbackKey = null,
        int $fallbackDefault = 7200,
        string $runningNote = self::DEFAULT_RUNNING_NOTE,
        string $queuedNote = self::DEFAULT_QUEUED_NOTE,
        string $queuedColumn = 'created_at',
        CompletedAtStamp $completedAtMode = CompletedAtStamp::OriginalStart,
        array $extraAttributes = [],
    ): EloquentCollection {
        $orphanedThreshold = now()->subSeconds(
            $this->resolveThresholdSeconds($thresholdKey, $fallbackKey, $fallbackDefault)
        );

        $orphanedRunning = $scope()
            ->where('status', $runningStatus)
            ->where($heartbeatColumn, '<', $orphanedThreshold)
            ->get();

        foreach ($orphanedRunning as $row) {
            $this->forceFail($row, $failedStatus, $errorField, $errorFieldHoldsJson, $runningNote, $completedAtMode, $extraAttributes);
        }

        $staleQueued = $scope()
            ->where('status', $queuedStatus)
            ->where($queuedColumn, '<', $orphanedThreshold)
            ->get();

        foreach ($staleQueued as $row) {
            $this->forceFail($row, $failedStatus, $errorField, $errorFieldHoldsJson, $queuedNote, $completedAtMode, $extraAttributes);
        }

        return $orphanedRunning->concat($staleQueued)->values();
    }

    /**
     * @template TModel of Model
     *
     * @param  Closure(): Builder<TModel>  $scope
     * @param  CompletedAtStamp  $completedAtMode  CompletedAtStamp::OriginalStart (default) or CompletedAtStamp::Now
     * @param  array<string, mixed>  $extraAttributes  Additional attributes merged into the single failure write (e.g. deploy's phase/log_tail clearing). Engine-owned keys ('status', 'completed_at', and $errorField) are stripped before the merge and cannot be overridden by a caller.
     * @return int The number of rows flipped to FAILED
     */
    public function reap(
        Closure $scope,
        BackedEnum $runningStatus,
        BackedEnum $queuedStatus,
        BackedEnum $failedStatus,
        string $heartbeatColumn,
        string $errorField,
        bool $errorFieldHoldsJson,
        string $thresholdKey,
        ?string $fallbackKey = null,
        int $fallbackDefault = 7200,
        string $runningNote = self::DEFAULT_RUNNING_NOTE,
        string $queuedNote = self::DEFAULT_QUEUED_NOTE,
        string $queuedColumn = 'created_at',
        CompletedAtStamp $completedAtMode = CompletedAtStamp::OriginalStart,
        array $extraAttributes = [],
    ): int {
        return $this->reapRows(
            scope: $scope,
            runningStatus: $runningStatus,
            queuedStatus: $queuedStatus,
            failedStatus: $failedStatus,
            heartbeatColumn: $heartbeatColumn,
            errorField: $errorField,
            errorFieldHoldsJson: $errorFieldHoldsJson,
            thresholdKey: $thresholdKey,
            fallbackKey: $fallbackKey,
            fallbackDefault: $fallbackDefault,
            runningNote: $runningNote,
            queuedNote: $queuedNote,
            queuedColumn: $queuedColumn,
            completedAtMode: $completedAtMode,
            extraAttributes: $extraAttributes,
        )->count();
    }

    /**
     * Flip a stranded row to FAILED with the domain's error note.
     *
     * By default reaped rows carry their original start time so cadence windows
     * and displays read them truthfully: QUEUED rows use created_at, RUNNING
     * rows use started_at (fallback updated_at). The `$completedAtMode` parameter
     * overrides this: CompletedAtStamp::Now stamps the reap moment instead — used only by the
     * deploy domain, whose reaped rows must look exactly like
     * MigrationDeployer-failed rows (which stamp completed_at = now() at
     * MigrationDeployer::recordWholeRunFailure and the planning-failure write). `$extraAttributes` is merged
     * into the same single failure write (e.g. deploy's phase/log_tail clearing),
     * so no second update is needed.
     *
     * @param  CompletedAtStamp  $completedAtMode  CompletedAtStamp::OriginalStart (default) or CompletedAtStamp::Now
     * @param  array<string, mixed>  $extraAttributes  Extra columns merged into the failure write; engine-owned keys ('status', 'completed_at', and $errorField) are stripped before the merge and cannot override the engine's values.
     */
    private function forceFail(
        Model $row,
        BackedEnum $failedStatus,
        string $errorField,
        bool $errorFieldHoldsJson,
        string $note,
        CompletedAtStamp $completedAtMode = CompletedAtStamp::OriginalStart,
        array $extraAttributes = [],
    ): void {
        $status = $row->getAttribute('status');
        $statusValue = $status instanceof BackedEnum ? $status->value : $status;
        $originalStart = match ((string) $statusValue) {
            'queued' => $row->getAttribute('created_at'),
            'running' => $row->getAttribute('started_at') ?? $row->getAttribute('updated_at'),
            default => $row->getAttribute('created_at'),
        };

        $completedAt = $completedAtMode === CompletedAtStamp::Now ? now() : $originalStart;

        $attributes = [
            'status' => $failedStatus,
            'completed_at' => $completedAt,
        ];

        if ($errorFieldHoldsJson) {
            $attributes[$errorField] = array_merge(
                (array) ($row->getAttribute($errorField) ?? []),
                ['error' => $note],
            );
        } else {
            $attributes[$errorField] = $note;
        }

        // Engine-owned keys must never be overridden by a caller's extraAttributes:
        // strip them before the merge so a reaped row can never be un-FAILED.
        unset($extraAttributes['status'], $extraAttributes['completed_at'], $extraAttributes[$errorField]);

        $attributes = array_merge($attributes, $extraAttributes);

        $row->update($attributes);
    }

    /**
     * Resolve the reap threshold in seconds.
     *
     * Both arms are null-safe: an EXISTS-with-null config key must not collapse
     * to a catastrophic 0.
     */
    private function resolveThresholdSeconds(string $thresholdKey, ?string $fallbackKey, int $fallbackDefault): int
    {
        // two-argument config returns null for an EXISTS-with-null key — hence the ?? chains
        $threshold = config($thresholdKey) ?? ($fallbackKey !== null ? (config($fallbackKey) ?? $fallbackDefault) : $fallbackDefault);

        return (int) $threshold;
    }
}
