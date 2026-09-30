<?php

namespace App\Services\Verification;

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\DiskLayoutAdvisory;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;

class RecoveryScoreCalculator
{
    public function __construct(
        protected VerificationCadence $cadence
    ) {}

    public function backupCompletedScore(Server $server): int
    {
        // The ordering is spelled out rather than left to `latest('completed_at')`
        // because a RUNNING run has a NULL completed_at, and Postgres orders NULLs
        // FIRST on a DESC: a run that never finished would be named "most recent".
        $latestBackup = Backup::query()
            ->where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        return $latestBackup !== null ? 20 : 0;
    }

    public function dbDumpIntegrityScore(Server $server): ?int
    {
        // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
        $latestBackup = Backup::query()
            ->where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($latestBackup === null) {
            return null;
        }

        $dbDumps = $latestBackup->manifest['db_dumps'] ?? [];

        if (empty($dbDumps)) {
            return null;
        }

        // Check that all db dumps ran successfully
        foreach ($dbDumps as $dump) {
            if (($dump['status'] ?? '') !== 'ok') {
                return 0;
            }
        }

        // Verify db dumps are present in snapshot (restic checksum verified)
        $stagingDir = $this->getStagingDir($server, $latestBackup);
        $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];

        if (! in_array($stagingDir, $snapshotPaths, true)) {
            return 0;
        }

        return 20;
    }

    /**
     * Get the staging directory path for a backup — must mirror
     * BackupRunner::buildStagingDir() exactly: {base}/{serverId}/{backupId}/dumps.
     */
    protected function getStagingDir(Server $server, Backup $backup): string
    {
        $baseDir = config('backup.staging_dir', '/var/tmp/stratum');

        return "{$baseDir}/{$server->getKey()}/{$backup->getKey()}/dumps";
    }

    public function persistentVolumesScore(Server $server): int
    {
        // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
        $latestBackup = Backup::query()
            ->where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($latestBackup === null) {
            return 0;
        }

        $plan = $this->getLatestFinalizedPlan($server);

        if ($plan === null) {
            return 0;
        }

        $persistentItems = $plan->items()
            ->whereHas('classification', function ($query) {
                $query->where('data_nature', DataNature::PERSISTENT);
            })
            ->where('policy', Policy::REQUIRED)
            ->get();

        if ($persistentItems->isEmpty()) {
            return 20;
        }

        $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];

        $allPresent = $persistentItems->every(function (BackupPlanItem $item) use ($snapshotPaths) {
            $hostPath = $item->storageItem?->host_path;
            if ($hostPath === null) {
                return false;
            }

            return in_array($hostPath, $snapshotPaths, true);
        });

        return $allPresent ? 20 : 0;
    }

    public function derivedExcludedScore(Server $server): int
    {
        // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
        $latestBackup = Backup::query()
            ->where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($latestBackup === null) {
            return 0;
        }

        $plan = $this->getLatestFinalizedPlan($server);

        if ($plan === null) {
            return 0;
        }

        $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];

        $derivedInSnapshot = $plan->items()
            ->whereHas('classification', function ($query) {
                $query->where('data_nature', DataNature::DERIVED);
            })
            ->whereHas('storageItem')
            ->get()
            ->contains(function (BackupPlanItem $item) use ($snapshotPaths) {
                $hostPath = $item->storageItem?->host_path;
                if ($hostPath === null) {
                    return false;
                }

                return in_array($hostPath, $snapshotPaths, true);
            });

        return $derivedInSnapshot ? 0 : 10;
    }

    public function restoreSafetyScore(Server $server): ?int
    {
        $hasEscalatedAdvisory = $this->hasEscalatedAdvisory($server);

        if (! $hasEscalatedAdvisory) {
            return null;
        }

        $escalatedAdvisory = DiskLayoutAdvisory::query()
            ->whereHas('storageItem', function ($query) use ($server) {
                $query->where('server_id', $server->id);
            })
            ->first();

        $restoreSafetyRun = $escalatedAdvisory->lastRestoreSafetyResult;

        if ($restoreSafetyRun === null) {
            return 0;
        }

        return $restoreSafetyRun->status === VerificationRunStatus::PASSED ? 10 : 0;
    }

    public function verifiedRestoreScore(Server $server): int
    {
        $plan = $this->getLatestFinalizedPlan($server);

        if ($plan === null) {
            return 0;
        }

        $foldedWeight = $this->calculateFoldedWeight($server, $plan);

        // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
        $latestRestoreTest = VerificationRun::query()
            ->where('server_id', $server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::PASSED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($latestRestoreTest === null) {
            return 0;
        }

        $intervalMinutes = $this->cadence->restoreTestIntervalMinutes($plan);
        $windowStart = now()->subMinutes($intervalMinutes);

        if ($latestRestoreTest->completed_at < $windowStart) {
            return 0;
        }

        return 20 + $foldedWeight;
    }

    public function calculate(Server $server): RecoveryScore
    {
        $plan = $this->getLatestFinalizedPlan($server);

        $backupCompleted = $this->backupCompletedScore($server);
        $dbDumpIntegrity = $this->dbDumpIntegrityScore($server);
        $persistentVolumes = $this->persistentVolumesScore($server);
        $derivedExcluded = $this->derivedExcludedScore($server);
        $restoreSafety = $this->restoreSafetyScore($server);
        $verifiedRestore = $this->verifiedRestoreScore($server);

        $components = array_filter([
            'backup_completed_score' => $backupCompleted,
            'db_dump_integrity_score' => $dbDumpIntegrity,
            'persistent_volumes_score' => $persistentVolumes,
            'derived_excluded_score' => $derivedExcluded,
            'restore_safety_score' => $restoreSafety,
            'verified_restore_score' => $verifiedRestore,
        ], fn ($v) => $v !== null);

        $weightedSum = array_sum($components);

        [$total, $stalenessCapped, $unknownDataPenalty] = $this->applyModifiers($weightedSum, $server, $plan);

        $latestRestoreTest = VerificationRun::query()
            ->where('server_id', $server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::PASSED)
            // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        return RecoveryScore::create([
            'server_id' => $server->id,
            'verification_run_id' => $latestRestoreTest?->id,
            'backup_completed_score' => $backupCompleted,
            'db_dump_integrity_score' => $dbDumpIntegrity,
            'persistent_volumes_score' => $persistentVolumes,
            'derived_excluded_score' => $derivedExcluded,
            'restore_safety_score' => $restoreSafety,
            'verified_restore_score' => $verifiedRestore,
            'staleness_capped' => $stalenessCapped,
            'unknown_data_penalty' => $unknownDataPenalty,
            'total' => $total,
            'calculated_at' => now(),
        ]);
    }

    /**
     * Seam for GF-8b modifiers. Returns [$total, $stalenessCapped, $unknownDataPenalty].
     *
     * @return array{0: int, 1: bool, 2: int}
     */
    protected function applyModifiers(int $total, Server $server, ?BackupPlan $plan): array
    {
        $stalenessCapped = $this->checkStalenessCap($server, $plan);
        if ($stalenessCapped) {
            $total = min($total, 50);
        }

        $unknownDataPenalty = $this->calculateUnknownDataPenalty($plan);
        $total -= $unknownDataPenalty;

        $total = max(0, $total);

        return [$total, $stalenessCapped, $unknownDataPenalty];
    }

    protected function checkStalenessCap(Server $server, ?BackupPlan $plan): bool
    {
        // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
        $latestRestoreTest = VerificationRun::query()
            ->where('server_id', $server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::PASSED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($latestRestoreTest === null) {
            return true;
        }

        $windowMinutes = $plan !== null
            ? $this->cadence->stalenessWindowMinutes($plan)
            : config('verification.restore_test_interval_minutes', 10080) * config('verification.staleness_multiplier', 2);

        $windowStart = now()->subMinutes($windowMinutes);

        return $latestRestoreTest->completed_at < $windowStart;
    }

    protected function calculateUnknownDataPenalty(?BackupPlan $plan): int
    {
        if ($plan === null) {
            return 0;
        }

        $totalSize = (int) ($plan->total_size_bytes ?? 0);
        $unknownSize = (int) ($plan->unknown_size_bytes ?? 0);

        if ($totalSize <= 0) {
            return 0;
        }

        $percent = ($unknownSize / $totalSize) * 100;
        $penalty = (int) min(15, floor($percent / 5));

        return $penalty;
    }

    protected function getLatestFinalizedPlan(Server $server): ?BackupPlan
    {
        return BackupPlan::query()
            ->where('server_id', $server->id)
            ->whereNotNull('finalized_at')
            ->whereNull('blocked_reason')
            ->latest('finalized_at')
            ->first();
    }

    protected function calculateFoldedWeight(Server $server, BackupPlan $plan): int
    {
        $foldedWeight = 0;

        // DB component N/A when no detected DB
        $dbDumpScore = $this->dbDumpIntegrityScore($server);
        if ($dbDumpScore === null) {
            $foldedWeight += 20;
        }

        // Restore-safety N/A when no Proxmox guest with escalated path
        $restoreSafetyScore = $this->restoreSafetyScore($server);
        if ($restoreSafetyScore === null) {
            $foldedWeight += 10;
        }

        return $foldedWeight;
    }

    protected function hasEscalatedAdvisory(Server $server): bool
    {
        return DiskLayoutAdvisory::query()
            ->whereHas('storageItem', function ($query) use ($server) {
                $query->where('server_id', $server->id);
            })
            ->exists();
    }
}
