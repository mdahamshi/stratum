<?php

namespace App\Services\Reports;

use App\Enums\DataNature;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Backup\BackupSavings;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Support\Facades\Config;

class ReportSnapshotBuilder
{
    public function __construct(
        protected RecoveryScoreCalculator $calculator,
        protected VerificationCadence $cadence
    ) {}

    public function build(Server $server): Report
    {
        $latestRecoveryScore = $this->getLatestRecoveryScore($server);
        $latestBackup = $this->calculator->latestCompletedBackup($server);
        $latestRestoreTest = $this->calculator->latestCompletedRestoreTest($server);
        $latestFinalizedPlan = BackupPlan::latestFinalizedFor($server);

        $payload = [];

        // Score: only include when a RecoveryScore row exists
        if ($latestRecoveryScore !== null) {
            $payload['score'] = $this->buildScorePayload($latestRecoveryScore);
        }

        if ($latestBackup !== null) {
            $payload['latest_backup'] = [
                'status' => $latestBackup->status->value,
                'finished_at' => $latestBackup->completed_at?->toIso8601String(),
            ];

            $dbDumpPayload = $this->buildDbDumpPayload($latestRecoveryScore);
            if ($dbDumpPayload !== null) {
                $payload['db_dump'] = $dbDumpPayload;
            }
        }

        $payload['coverage'] = $this->buildCoveragePayload($server, $latestFinalizedPlan);

        $derivedExclusionPayload = $this->buildDerivedExclusionPayload($server, $latestFinalizedPlan, $latestBackup);
        if ($derivedExclusionPayload !== null) {
            $payload['derived_exclusion'] = $derivedExclusionPayload;
        }

        if ($latestRestoreTest !== null) {
            $restoreTestPayload = [
                'status' => $latestRestoreTest->status->value,
                'finished_at' => $latestRestoreTest->completed_at?->toIso8601String(),
            ];
            // Gate rto_seconds on the measured value itself, not timestamp presence
            if ($latestRestoreTest->rto_seconds !== null) {
                $restoreTestPayload['rto_seconds'] = $latestRestoreTest->rto_seconds;
            }
            $payload['latest_restore_test'] = $restoreTestPayload;
        }

        $payload['limitations'] = $this->buildLimitationsPayload($latestRecoveryScore, $latestFinalizedPlan, $latestRestoreTest);
        $payload['storage'] = $this->buildStoragePayload($latestBackup, $server);

        return Report::create([
            'server_id' => $server->id,
            'payload' => $payload,
            'payload_schema_version' => 1,
            'stratum_version' => Config::get('stratum.version'),
        ]);
    }

    private function getLatestRecoveryScore(Server $server): ?RecoveryScore
    {
        return RecoveryScore::query()
            ->where('server_id', $server->id)
            ->orderByRaw('calculated_at desc nulls last, id desc')
            ->first();
    }

    /**
     * @return array{
     *     total: int,
     *     components: array{
     *         backup: int,
     *         db_dump: int|null,
     *         persistent_volumes: int,
     *         derived_excluded: int,
     *         restore_safety: int|null,
     *         verified_restore: int
     *     },
     *     staleness_capped: bool,
     *     unknown_data_penalty: int
     * }
     */
    private function buildScorePayload(RecoveryScore $score): array
    {
        return [
            'total' => $score->total,
            'components' => [
                'backup' => $score->backup_completed_score,
                'db_dump' => $score->db_dump_integrity_score,
                'persistent_volumes' => $score->persistent_volumes_score,
                'derived_excluded' => $score->derived_excluded_score,
                'restore_safety' => $score->restore_safety_score,
                'verified_restore' => $score->verified_restore_score,
            ],
            'staleness_capped' => $score->staleness_capped,
            'unknown_data_penalty' => $score->unknown_data_penalty,
        ];
    }

    /**
     * @return array{persistent: int, derived: int, unresolved: int}
     */
    private function buildCoveragePayload(Server $server, ?BackupPlan $plan): array
    {
        $persistent = 0;
        $derived = 0;
        $unresolved = 0;

        if ($plan !== null) {
            $items = $plan->items()
                ->whereHas('classification')
                ->with('classification')
                ->get();

            foreach ($items as $item) {
                $classification = $item->classification;
                if ($classification === null) {
                    continue;
                }

                match ($classification->data_nature) {
                    DataNature::PERSISTENT => $persistent++,
                    DataNature::DERIVED => $derived++,
                    DataNature::UNRESOLVED => $unresolved++,
                    default => null,
                };
            }
        }

        return [
            'persistent' => $persistent,
            'derived' => $derived,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * @return array{count: int, nature: string}|null
     */
    private function buildDerivedExclusionPayload(Server $server, ?BackupPlan $plan, ?Backup $backup): ?array
    {
        if ($plan === null || $backup === null) {
            return null;
        }

        $derivedItems = $plan->items()
            ->whereHas('classification', function ($query) {
                $query->where('data_nature', DataNature::DERIVED);
            })
            ->whereHas('storageItem')
            ->with('storageItem')
            ->get();

        if ($derivedItems->isEmpty()) {
            return null;
        }

        $snapshotPaths = $backup->manifest['snapshot_paths'] ?? [];
        $excludedCount = 0;

        foreach ($derivedItems as $item) {
            $hostPath = $item->storageItem?->host_path;
            if ($hostPath !== null && ! in_array($hostPath, $snapshotPaths, true)) {
                $excludedCount++;
            }
        }

        if ($excludedCount === 0) {
            return null;
        }

        return [
            'count' => $excludedCount,
            'nature' => DataNature::DERIVED->value,
        ];
    }

    /**
     * Derive db_dump status from the frozen RecoveryScore row's db_dump_integrity_score.
     * Return domain (matches RecoveryScoreCalculator::dbDumpIntegrityScore):
     *   null -> omit the db_dump key entirely
     *   0    -> status: 'failed'
     *   20   -> status: 'verified'
     *
     * @return array{status: string}|null
     */
    private function buildDbDumpPayload(?RecoveryScore $score): ?array
    {
        if ($score === null) {
            return null;
        }

        $dbDumpScore = $score->db_dump_integrity_score;

        if ($dbDumpScore === null) {
            return null;
        }

        return [
            'status' => $dbDumpScore === 20 ? 'verified' : 'failed',
        ];
    }

    /**
     * @return list<string>
     */
    private function buildLimitationsPayload(?RecoveryScore $score, ?BackupPlan $plan, ?VerificationRun $latestRestoreTest): array
    {
        $limitations = [];

        if ($score !== null && $score->staleness_capped) {
            $limitations[] = 'staleness_cap';
        }

        if ($plan !== null) {
            if ($latestRestoreTest !== null) {
                $intervalMinutes = $this->cadence->restoreTestIntervalMinutes($plan);
                $windowStart = now()->subMinutes($intervalMinutes);
                if ($latestRestoreTest->completed_at < $windowStart) {
                    $limitations[] = 'cadence';
                }
            } else {
                $limitations[] = 'no_restore_test';
            }
        }

        return $limitations;
    }

    /**
     * @return array{backup_bytes?: int, transfer_bytes?: int, savings: array{baseline_bytes: ?int, scanned_bytes: ?int, stored_bytes: ?int, stored_source: string|null, reduction_pct: ?int, coverage_pct: ?int, excluded_bytes: ?int}}
     */
    private function buildStoragePayload(?Backup $backup, Server $server): array
    {
        $storage = [];

        if ($backup !== null && isset($backup->manifest['snapshot'])) {
            $snapshot = $backup->manifest['snapshot'];

            if (isset($snapshot['bytes_added'])) {
                $storage['backup_bytes'] = (int) $snapshot['bytes_added'];
            }

            if (isset($snapshot['total_bytes'])) {
                $storage['transfer_bytes'] = (int) $snapshot['total_bytes'];
            }
        }

        // Savings funnel from the domain savings service (resolved via the container).
        // Always emitted so the report can render "Not measured" when nothing was scanned yet.
        $storage['savings'] = app(BackupSavings::class)->forServer($server);

        return $storage;
    }
}
