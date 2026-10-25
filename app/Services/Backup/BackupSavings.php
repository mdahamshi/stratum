<?php

namespace App\Services\Backup;

use App\Models\BackupPlan;
use App\Models\Server;
use App\Services\Measurements\DiskFootprintCalculator;
use App\Services\Verification\RecoveryScoreCalculator;

class BackupSavings
{
    public function __construct(
        protected RecoveryScoreCalculator $scoreCalculator
    ) {}

    /**
     * @return array{baseline_bytes: ?int, scanned_bytes: ?int, stored_bytes: ?int,
     *   stored_source: 'latest'|null, reduction_pct: ?int, coverage_pct: ?int,
     *   excluded_bytes: ?int}
     */
    public function forServer(Server $server, ?int $baselineBytes = null): array
    {
        $baselineBytes ??= app(DiskFootprintCalculator::class)->forServer($server);

        $latestCompleted = $this->scoreCalculator->latestCompletedBackup($server);

        $scannedBytes = null;
        $storedBytes = null;
        $storedSource = null;

        if ($latestCompleted && is_array($latestCompleted->manifest)) {
            $snapshot = $latestCompleted->manifest['snapshot'] ?? null;
            if (is_array($snapshot)) {
                if (isset($snapshot['total_bytes']) && is_numeric($snapshot['total_bytes'])) {
                    $scannedBytes = (int) $snapshot['total_bytes'];
                }

                if (isset($snapshot['stored_bytes']) && is_numeric($snapshot['stored_bytes'])) {
                    $storedBytes = (int) $snapshot['stored_bytes'];
                    $storedSource = 'latest';
                }
            }
        }

        $reductionPct = null;
        if (is_int($baselineBytes) && $baselineBytes > 0 && is_int($storedBytes) && $storedBytes > 0) {
            $reductionPct = (int) round(($baselineBytes - $storedBytes) / $baselineBytes * 100);
        }

        $coveragePct = null;
        if (is_int($scannedBytes) && $scannedBytes > 0 && is_int($baselineBytes) && $baselineBytes > 0) {
            $coveragePct = (int) round($scannedBytes / $baselineBytes * 100);
        }

        $latestPlan = BackupPlan::latestFinalizedFor($server);
        $excludedBytes = null;
        if ($latestPlan && $latestPlan->excluded_size_bytes !== null) {
            $excludedBytes = (int) $latestPlan->excluded_size_bytes;
        }

        return [
            'baseline_bytes' => $baselineBytes,
            'scanned_bytes' => $scannedBytes,
            'stored_bytes' => $storedBytes,
            'stored_source' => $storedSource,
            'reduction_pct' => $reductionPct,
            'coverage_pct' => $coveragePct,
            'excluded_bytes' => $excludedBytes,
        ];
    }
}
