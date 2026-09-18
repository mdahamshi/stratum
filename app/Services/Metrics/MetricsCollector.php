<?php

namespace App\Services\Metrics;

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Pure computation service for daily metric snapshots.
 *
 * All metrics are per-server and derived from current database state.
 * No external I/O, no side effects — safe to call from a scheduled job.
 */
class MetricsCollector
{
    /**
     * Collect all daily metrics for a server.
     *
     * @return array{
     *     classified_items: int,
     *     unknown_items: int,
     *     unknown_bytes: int|null,
     *     included_bytes: int|null,
     *     excluded_bytes: int|null,
     *     restores_total: int,
     *     restores_failed: int,
     *     verification_runs_total: int,
     *     verification_runs_failed: int,
     *     avg_rto_seconds: int|null,
     *     first_backup_seconds: int|null,
     * }
     */
    public function collect(Server $server): array
    {
        $unknownClassifications = $this->getUnknownClassifications($server);
        $unknownItemsCount = $unknownClassifications->count();
        $unknownBytes = $this->calculateUnknownBytes($unknownClassifications);

        $latestPlan = $this->getLatestBackupPlan($server);
        $includedBytes = $latestPlan ? $this->calculateIncludedBytes($latestPlan) : null;
        $excludedBytes = $latestPlan ? $this->calculateExcludedBytes($latestPlan) : null;

        $restoresTotal = Restore::where('server_id', $server->id)->count();
        $restoresFailed = Restore::where('server_id', $server->id)
            ->where('status', RestoreStatus::FAILED)
            ->count();

        $verificationRunsTotal = VerificationRun::where('server_id', $server->id)->count();
        $verificationRunsFailed = VerificationRun::where('server_id', $server->id)
            ->where('status', VerificationRunStatus::FAILED)
            ->count();

        $avgRtoSeconds = $this->calculateAvgRtoSeconds($server);
        $firstBackupSeconds = $this->calculateFirstBackupSeconds($server);

        // Total classified items = all classifications for this server's storage items
        $classifiedItems = Classification::whereHas('storageItem', function (Builder $query) use ($server): void {
            $query->where('server_id', $server->id);
        })->count();

        return [
            'classified_items' => $classifiedItems,
            'unknown_items' => $unknownItemsCount,
            'unknown_bytes' => $unknownBytes,
            'included_bytes' => $includedBytes,
            'excluded_bytes' => $excludedBytes,
            'restores_total' => $restoresTotal,
            'restores_failed' => $restoresFailed,
            'verification_runs_total' => $verificationRunsTotal,
            'verification_runs_failed' => $verificationRunsFailed,
            'avg_rto_seconds' => $avgRtoSeconds,
            'first_backup_seconds' => $firstBackupSeconds,
        ];
    }

    /**
     * Get classifications with tier UNKNOWN for the server's storage items.
     *
     * @return Collection<int, Classification>
     */
    private function getUnknownClassifications(Server $server): Collection
    {
        return Classification::whereHas('storageItem', function (Builder $query) use ($server): void {
            $query->where('server_id', $server->id);
        })->where('tier', Tier::UNKNOWN)->get();
    }

    /**
     * Sum size_bytes of storage items that have UNKNOWN tier classifications.
     * Null sizes count as 0.
     *
     * @param  Collection<int, Classification>  $classifications
     */
    private function calculateUnknownBytes($classifications): int
    {
        if ($classifications->isEmpty()) {
            return 0;
        }

        $storageItemIds = $classifications->pluck('storage_item_id')->unique()->filter()->values()->all();

        if (empty($storageItemIds)) {
            return 0;
        }

        $sum = StorageItem::whereIn('id', $storageItemIds)
            ->whereNotNull('size_bytes')
            ->sum('size_bytes');

        return $sum > 0 ? (int) $sum : 0;
    }

    /**
     * Get the most recently created backup plan for the server.
     */
    private function getLatestBackupPlan(Server $server): ?BackupPlan
    {
        return BackupPlan::where('server_id', $server->id)
            ->latest('created_at')
            ->first();
    }

    /**
     * Sum size_bytes of included backup plan items.
     */
    private function calculateIncludedBytes(BackupPlan $plan): int
    {
        $sum = BackupPlanItem::where('plan_id', $plan->id)
            ->where('included', true)
            ->whereNotNull('size_bytes')
            ->sum('size_bytes');

        return $sum > 0 ? (int) $sum : 0;
    }

    /**
     * Sum size_bytes of excluded backup plan items.
     */
    private function calculateExcludedBytes(BackupPlan $plan): int
    {
        $sum = BackupPlanItem::where('plan_id', $plan->id)
            ->where('included', false)
            ->whereNotNull('size_bytes')
            ->sum('size_bytes');

        return $sum > 0 ? (int) $sum : 0;
    }

    /**
     * Calculate integer mean of rto_seconds for PASSED verification runs.
     */
    private function calculateAvgRtoSeconds(Server $server): ?int
    {
        $runs = VerificationRun::where('server_id', $server->id)
            ->where('status', VerificationRunStatus::PASSED)
            ->whereNotNull('rto_seconds')
            ->pluck('rto_seconds')
            ->filter(fn ($v): bool => $v !== null)
            ->map(fn ($v): int => (int) $v)
            ->all();

        if (empty($runs)) {
            return null;
        }

        return (int) round(array_sum($runs) / count($runs));
    }

    /**
     * Seconds from server creation to first completed backup.
     */
    private function calculateFirstBackupSeconds(Server $server): ?int
    {
        $firstBackup = Backup::where('server_id', $server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->whereNotNull('completed_at')
            ->orderBy('completed_at')
            ->first();

        if (! $firstBackup || ! $firstBackup->completed_at || ! $server->created_at) {
            return null;
        }

        return (int) $server->created_at->diffInSeconds($firstBackup->completed_at);
    }
}
