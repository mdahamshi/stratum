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
use App\Support\ByteSize;

class RecoveryScoreCalculator
{
    protected const LATEST_COMPLETED_ORDERING = 'completed_at desc nulls last, id desc';

    public function __construct(
        protected VerificationCadence $cadence
    ) {}

    public function latestCompletedBackup(Server $server, bool $restorableOnly = false): ?Backup
    {
        $query = Backup::query()
            ->where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED);

        if ($restorableOnly) {
            $query->whereNotNull('snapshot_id');
        }

        return $query->orderByRaw(self::LATEST_COMPLETED_ORDERING)
            ->first();
    }

    public function latestCompletedVerificationRun(Server $server, VerificationRunKind $kind, VerificationRunStatus $status): ?VerificationRun
    {
        return VerificationRun::query()
            ->where('server_id', $server->id)
            ->where('kind', $kind)
            ->where('status', $status)
            ->orderByRaw(self::LATEST_COMPLETED_ORDERING)
            ->first();
    }

    /**
     * Returns the latest completed backup for a server.
     *
     * The ordering is spelled out rather than left to `latest('completed_at')`
     * because a RUNNING run has a NULL completed_at, and Postgres orders NULLs
     * FIRST on a DESC: a run that never finished would be named "most recent".
     */
    public function backupCompletedScore(Server $server): int
    {
        $latestBackup = $this->latestCompletedBackup($server);

        return $latestBackup !== null ? 20 : 0;
    }

    public function dbDumpIntegrityScore(Server $server): ?int
    {
        $latestBackup = $this->latestCompletedBackup($server);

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
        $baseDir = config('backup.staging_dir');

        return "{$baseDir}/{$server->getKey()}/{$backup->getKey()}/dumps";
    }

    public function persistentVolumesScore(Server $server): int
    {
        $latestBackup = $this->latestCompletedBackup($server);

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
        $latestBackup = $this->latestCompletedBackup($server);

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
            ->active()
            ->whereHas('storageItem', function ($query) use ($server) {
                $query->where('server_id', $server->id);
            })
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        $restoreSafetyRun = $escalatedAdvisory->lastRestoreSafetyResult;

        if ($restoreSafetyRun === null) {
            return 0;
        }

        return $restoreSafetyRun->status === VerificationRunStatus::PASSED ? 10 : 0;
    }

    public function latestCompletedRestoreTest(Server $server): ?VerificationRun
    {
        return $this->latestCompletedVerificationRun(
            $server,
            VerificationRunKind::RESTORE_TEST,
            VerificationRunStatus::PASSED
        );
    }

    /**
     * Returns the latest passed restore-test run for a server.
     *
     * The ordering is spelled out rather than left to `latest('completed_at')`
     * because a RUNNING run has a NULL completed_at, and Postgres orders NULLs
     * FIRST on a DESC: a run that never finished would be named "most recent".
     */
    public function verifiedRestoreScore(Server $server): int
    {
        $plan = $this->getLatestFinalizedPlan($server);

        if ($plan === null) {
            return 0;
        }

        $foldedWeight = $this->calculateFoldedWeight($server, $plan);

        $latestRestoreTest = $this->latestCompletedRestoreTest($server);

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

    /**
     * @return array<string, list<string>>
     */
    public function failureDetails(Server $server): array
    {
        $details = [];

        // backup_completed_score
        if ($this->backupCompletedScore($server) === 0) {
            $details['backup_completed_score'] = ['No completed backup yet.'];
        }

        // db_dump_integrity_score
        if ($this->dbDumpIntegrityScore($server) === 0) {
            $latestBackup = $this->latestCompletedBackup($server);
            $lines = [];

            $dbDumps = $latestBackup !== null ? ($latestBackup->manifest['db_dumps'] ?? []) : [];
            foreach ($dbDumps as $dump) {
                if (($dump['status'] ?? '') !== 'ok') {
                    $service = $dump['service'] ?? $dump['engine'] ?? '';
                    $lines[] = "{$service} dump {$dump['status']}";
                }
            }

            if ($latestBackup !== null) {
                $stagingDir = $this->getStagingDir($server, $latestBackup);
                $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];
                if (! in_array($stagingDir, $snapshotPaths, true) && ! empty($dbDumps)) {
                    $lines[] = 'The dump staging directory is not in the latest snapshot.';
                }
            }

            if ($lines !== []) {
                $details['db_dump_integrity_score'] = $lines;
            }
        }

        // persistent_volumes_score
        if ($this->persistentVolumesScore($server) === 0) {
            $latestBackup = $this->latestCompletedBackup($server);
            $plan = $this->getLatestFinalizedPlan($server);
            $lines = [];

            if ($latestBackup === null) {
                $lines[] = 'No completed backup to check.';
            } elseif ($plan === null) {
                $lines[] = 'No finalized backup plan to check.';
            } else {
                $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];
                $persistentItems = $plan->items()
                    ->whereHas('classification', function ($query) {
                        $query->where('data_nature', DataNature::PERSISTENT);
                    })
                    ->where('policy', Policy::REQUIRED)
                    ->get();

                foreach ($persistentItems as $item) {
                    $storageItem = $item->storageItem;
                    if ($storageItem === null) {
                        continue;
                    }
                    $hostPath = $storageItem->host_path;
                    if ($hostPath === null || in_array($hostPath, $snapshotPaths, true)) {
                        continue;
                    }

                    $displayName = $storageItem->application?->displayName() ?? $storageItem->mount_path;
                    $mountPath = $storageItem->mount_path;
                    $humanSize = ByteSize::from($storageItem->size_bytes)->toNullableHuman();
                    $lines[] = "{$displayName} {$mountPath} ({$humanSize}) is not in the latest backup.";
                }
            }

            if ($lines !== []) {
                $details['persistent_volumes_score'] = $lines;
            }
        }

        // derived_excluded_score
        if ($this->derivedExcludedScore($server) === 0) {
            $latestBackup = $this->latestCompletedBackup($server);
            $plan = $this->getLatestFinalizedPlan($server);
            $lines = [];

            if ($latestBackup === null) {
                $lines[] = 'No completed backup to check.';
            } elseif ($plan === null) {
                $lines[] = 'No finalized backup plan to check.';
            } else {
                $snapshotPaths = $latestBackup->manifest['snapshot_paths'] ?? [];
                $derivedItems = $plan->items()
                    ->whereHas('classification', function ($query) {
                        $query->where('data_nature', DataNature::DERIVED);
                    })
                    ->whereHas('storageItem')
                    ->get();

                foreach ($derivedItems as $item) {
                    $storageItem = $item->storageItem;
                    if ($storageItem === null) {
                        continue;
                    }
                    $hostPath = $storageItem->host_path;
                    if ($hostPath === null || ! in_array($hostPath, $snapshotPaths, true)) {
                        continue;
                    }

                    $displayName = $storageItem->application?->displayName() ?? $storageItem->mount_path;
                    $mountPath = $storageItem->mount_path;
                    $lines[] = "{$displayName} {$mountPath} derived data is in the latest backup.";
                }
            }

            if ($lines !== []) {
                $details['derived_excluded_score'] = $lines;
            }
        }

        // restore_safety_score
        if ($this->restoreSafetyScore($server) === 0) {
            $hasEscalated = $this->hasEscalatedAdvisory($server);
            if ($hasEscalated) {
                $advisory = DiskLayoutAdvisory::query()
                    ->active()
                    ->whereHas('storageItem', function ($query) use ($server) {
                        $query->where('server_id', $server->id);
                    })
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->first();

                $run = $advisory?->lastRestoreSafetyResult;
                if ($run === null) {
                    $details['restore_safety_score'] = ['No restore-safety run yet.'];
                } else {
                    $reasons = $run->results['reasons'] ?? [];
                    $details['restore_safety_score'] = ['The restore-safety run failed: '.implode(', ', $reasons).'.'];
                }
            }
        }

        // verified_restore_score
        if ($this->verifiedRestoreScore($server) === 0) {
            $plan = $this->getLatestFinalizedPlan($server);
            $latestRestoreTest = $this->latestCompletedRestoreTest($server);

            if ($plan === null) {
                $details['verified_restore_score'] = ['No finalized backup plan.'];
            } elseif ($latestRestoreTest === null) {
                $details['verified_restore_score'] = ['No passed verified restore test.'];
            } else {
                $intervalMinutes = $this->cadence->restoreTestIntervalMinutes($plan);
                $windowStart = now()->subMinutes($intervalMinutes);
                if ($latestRestoreTest->completed_at < $windowStart) {
                    $details['verified_restore_score'] = ['The latest passed run is older than the verification window.'];
                }
            }
        }

        return $details;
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

        $latestRestoreTest = $this->latestCompletedRestoreTest($server);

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
        $latestRestoreTest = $this->latestCompletedRestoreTest($server);

        if ($latestRestoreTest === null) {
            return true;
        }

        $windowMinutes = $plan !== null
            ? $this->cadence->stalenessWindowMinutes($plan)
            : config('verification.restore_test_interval_minutes') * config('verification.staleness_multiplier');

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
        return BackupPlan::latestFinalizedFor($server);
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
            ->active()
            ->whereHas('storageItem', function ($query) use ($server) {
                $query->where('server_id', $server->id);
            })
            ->exists();
    }
}
