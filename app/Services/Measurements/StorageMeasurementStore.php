<?php

namespace App\Services\Measurements;

use App\Models\Server;
use App\Models\StorageItem;
use App\Models\StorageItemSizeSnapshot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Append-only measurement history store for storage item sizes and disk usage.
 *
 * This is the ONLY code that reads or writes the snapshot tables.
 * The collector job writes, the evaluator reads, and NO other caller touches them.
 *
 * Invariants:
 * - Snapshots are append-only, never mutated
 * - Retention is the module's policy: prune per-subject older than 30 days
 * - Nearest-snapshot-to-window-start matching stays hidden inside the module
 */
class StorageMeasurementStore
{
    public const int RETENTION_DAYS = 30;

    /**
     * Record a storage item size snapshot.
     */
    public function recordItemSize(StorageItem $item, int $sizeBytes): void
    {
        $item->sizeSnapshots()->create([
            'size_bytes' => $sizeBytes,
            'recorded_at' => now(),
        ]);

        $this->pruneItemSnapshots($item);
    }

    /**
     * Record a disk usage snapshot for a server mount target.
     */
    public function recordDiskUsage(Server $server, string $mountTarget, int $usedBytes, int $totalBytes, ?string $filesystem = null): void
    {
        $server->diskUsageSnapshots()->create([
            'filesystem' => $filesystem,
            'mount_target' => $mountTarget,
            'used_bytes' => $usedBytes,
            'total_bytes' => $totalBytes,
            'recorded_at' => now(),
        ]);

        $this->pruneDiskSnapshots($server, $mountTarget);
    }

    /**
     * Get the growth (size delta) of a storage item over a time window.
     *
     * Returns null if less than a full window of history exists (the first-poll edge).
     * Callers treat null as *cannot-know*, never as zero.
     */
    public function itemGrowthOver(StorageItem $item, int $windowHours): ?int
    {
        $windowStart = now()->subHours($windowHours);
        $queryStart = now()->subHours($windowHours + 24);

        $snapshots = $item->sizeSnapshots()
            ->where('recorded_at', '>=', $queryStart)
            ->orderBy('recorded_at')
            ->get(['recorded_at', 'size_bytes']);

        if ($snapshots->count() < 2) {
            return null;
        }

        $earliest = $this->lastSnapshotAtOrBefore($snapshots, $windowStart);
        $latest = $snapshots->last();

        if ($earliest === null || $earliest->recorded_at->gte($latest->recorded_at)) {
            return null;
        }

        // A 0-byte anchor is an unresolved measurement, not empty data (du on an
        // unmounted autofs/NFS stub returns 0). Callers treat null as cannot-know,
        // never as zero, so we must not compute growth from a zero anchor.
        if ($earliest->size_bytes === 0) {
            return null;
        }

        return $latest->size_bytes - $earliest->size_bytes;
    }

    /**
     * Get the latest disk usage for a server mount target.
     *
     * @return array{used_bytes: int, total_bytes: int, used_pct: float}|null
     */
    public function latestDiskUsage(Server $server, string $mountTarget): ?array
    {
        $snapshot = $server->diskUsageSnapshots()
            ->where('mount_target', $mountTarget)
            ->latest('recorded_at')
            ->first(['used_bytes', 'total_bytes', 'recorded_at']);

        if ($snapshot === null) {
            return null;
        }

        return [
            'used_bytes' => $snapshot->used_bytes,
            'total_bytes' => $snapshot->total_bytes,
            'used_pct' => $snapshot->total_bytes > 0
                ? ($snapshot->used_bytes / $snapshot->total_bytes) * 100
                : 0.0,
        ];
    }

    /**
     * Get per-item growth on a specific mount, largest first.
     * Feeds disk-alert named-cause contributions.
     *
     * @return Collection<int, array{item: StorageItem, growth_bytes: int<1, max>}>
     */
    public function itemGrowthByMount(Server $server, string $mountTarget, int $windowHours): Collection
    {
        $items = $server->storageItems()
            ->where(fn ($q) => $q->where('host_path', $mountTarget)->orWhere('host_path', 'like', $mountTarget.'/%'))
            ->get();

        return $items
            ->map(function (StorageItem $item) use ($windowHours): ?array {
                $growth = $this->itemGrowthOver($item, $windowHours);

                if ($growth === null || $growth <= 0) {
                    return null;
                }

                return [
                    'item' => $item,
                    'growth_bytes' => $growth,
                ];
            })
            ->filter()
            ->sortByDesc('growth_bytes')
            ->values();
    }

    /**
     * Prune item size snapshots older than retention period.
     */
    private function pruneItemSnapshots(StorageItem $item): void
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        $item->sizeSnapshots()
            ->where('recorded_at', '<', $cutoff)
            ->delete();
    }

    /**
     * Prune disk usage snapshots older than retention period for a mount target.
     */
    private function pruneDiskSnapshots(Server $server, string $mountTarget): void
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        $server->diskUsageSnapshots()
            ->where('mount_target', $mountTarget)
            ->where('recorded_at', '<', $cutoff)
            ->delete();
    }

    /**
     * Find the last snapshot at or before the target time (the window-start anchor).
     *
     * @param  Collection<int, StorageItemSizeSnapshot>  $snapshots  ascending by recorded_at
     */
    private function lastSnapshotAtOrBefore(Collection $snapshots, CarbonInterface $target): ?StorageItemSizeSnapshot
    {
        $targetSeconds = $target->getTimestamp();
        $result = null;

        foreach ($snapshots as $snapshot) {
            if ($snapshot->recorded_at->getTimestamp() <= $targetSeconds) {
                $result = $snapshot;
            }
        }

        return $result;
    }
}
