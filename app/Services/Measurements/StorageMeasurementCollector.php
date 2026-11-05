<?php

namespace App\Services\Measurements;

use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\DockerVolumePath;
use App\Services\StorageDiscovery\DockerVolumeSizeParser;
use App\Services\StorageDiscovery\DuSizeParser;
use App\Support\ShellQuote;
use Illuminate\Support\Collection;

/**
 * Lightweight scheduled measurement collector — re-sizes existing items only.
 *
 * Three SSH round trips per server (fail-soft per batch):
 *   1. Batched `du -sb` of bind-mount host paths (non-stale, non-tmpfs, host_path present)
 *   2. `docker system df -v` once for named volumes
 *   3. `df -B1 -P` once for disk usage (POSIX-parseable, byte units)
 *
 * Discovery owns item appearance/disappearance; measurement only re-sizes what exists.
 * Stale and tmpfs items are skipped. TimeoutException leaves that pass unrecorded.
 */
class StorageMeasurementCollector
{
    public const int DU_TIMEOUT_SECONDS = 1200;

    public const int DF_TIMEOUT_SECONDS = 60;

    public const string BATCHED_DU_COMMAND = 'du -sb {paths} 2>/dev/null';

    public const string DOCKER_DF_V_COMMAND = 'docker system df -v';

    public const string DISK_USAGE_COMMAND = 'df -B1 -P';

    public function __construct(
        protected ServerExecutor $executor,
        protected StorageMeasurementStore $store,
    ) {}

    /**
     * Collect measurements for a server.
     *
     * @return array{items_measured: int, volumes_measured: int, mounts_measured: int}
     */
    public function collect(Server $server): array
    {
        $items = $this->eligibleItems($server);

        $itemsMeasured = $this->collectItemSizes($server, $items);
        $volumesMeasured = $this->collectVolumeSizes($server, $items);
        $mountsMeasured = $this->collectDiskUsage($server);

        $this->executor->disconnect($server);

        return [
            'items_measured' => $itemsMeasured,
            'volumes_measured' => $volumesMeasured,
            'mounts_measured' => $mountsMeasured,
        ];
    }

    /**
     * Get non-stale items eligible for sizing.
     *
     * @return Collection<int, StorageItem>
     */
    private function eligibleItems(Server $server): Collection
    {
        return $server->storageItems()
            ->where('is_stale', false)
            ->get();
    }

    /**
     * Collect bind-mount sizes via batched du (round trip 1).
     */
    /** @param Collection<int, StorageItem> $items */
    private function collectItemSizes(Server $server, Collection $items): int
    {
        $bindItems = $items->filter(
            fn (StorageItem $item): bool => $item->mount_type !== MountType::VOLUME
                && $item->host_path !== null
                && ! $item->is_tmpfs
                && ! $item->is_not_backable
                && DockerVolumePath::volumeName($item->host_path) === null,
        )->values();

        if ($bindItems->isEmpty()) {
            return 0;
        }

        $paths = array_values($bindItems->pluck('host_path')->all());

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{paths}', ShellQuote::paths($paths), self::BATCHED_DU_COMMAND),
                self::DU_TIMEOUT_SECONDS,
            );
        } catch (TimeoutException) {
            return 0;
        }

        $sizesByPath = collect(DuSizeParser::parseAll($result->stdout))
            ->mapWithKeys(fn (array $row): array => [$row['path'] => $row['size_bytes']]);

        $measured = 0;
        foreach ($bindItems as $item) {
            $sizeBytes = $sizesByPath[$item->host_path] ?? null;

            if ($sizeBytes !== null) {
                $this->store->recordItemSize($item, $sizeBytes);
                $measured++;
            }
        }

        return $measured;
    }

    /**
     * Collect named volume sizes via docker system df -v (round trip 2).
     *
     * Also covers bind mounts whose host path is a Docker volume root (or its
     * `_data` directory): those paths are root-locked Docker internals, so they
     * are sized from the same df-v map via DockerVolumePath instead of `du`.
     */
    /** @param Collection<int, StorageItem> $items */
    private function collectVolumeSizes(Server $server, Collection $items): int
    {
        $volumeItems = $items->filter(function (StorageItem $item): bool {
            if ($item->mount_type === MountType::VOLUME) {
                return $item->docker_volume_name !== null
                    && $item->docker_volume_name !== '';
            }

            return ! $item->is_tmpfs
                && DockerVolumePath::volumeName($item->host_path) !== null;
        })->values();

        if ($volumeItems->isEmpty()) {
            return 0;
        }

        try {
            $result = $this->executor->execute(
                $server,
                self::DOCKER_DF_V_COMMAND,
            );
        } catch (TimeoutException) {
            return 0;
        }

        $volumeSizes = DockerVolumeSizeParser::parseAll($result->stdout);

        $measured = 0;
        foreach ($volumeItems as $item) {
            $volumeName = $item->docker_volume_name ?? DockerVolumePath::volumeName($item->host_path);
            $sizeBytes = $volumeName === null ? null : ($volumeSizes[$volumeName] ?? null);

            if ($sizeBytes !== null) {
                $this->store->recordItemSize($item, $sizeBytes);
                $measured++;
            }
        }

        return $measured;
    }

    /**
     * Collect disk usage via df -B1 -P (round trip 3).
     *
     * Parses POSIX df output: each line has
     *   filesystem  1K-blocks  used  available  capacity  mounted_on
     * With -B1, blocks are 1-byte units, so used/total are bytes.
     */
    private function collectDiskUsage(Server $server): int
    {
        try {
            $result = $this->executor->execute(
                $server,
                self::DISK_USAGE_COMMAND,
                self::DF_TIMEOUT_SECONDS,
            );
        } catch (TimeoutException) {
            return 0;
        }

        $mounts = $this->parseDfOutput($result->stdout);

        $measured = 0;
        foreach ($mounts as $mount) {
            $this->store->recordDiskUsage(
                $server,
                $mount['mount_target'],
                $mount['used_bytes'],
                $mount['total_bytes'],
                $mount['filesystem'],
            );
            $measured++;
        }

        return $measured;
    }

    /**
     * Parse POSIX `df -B1 -P` output.
     *
     * @return list<array{filesystem: string, mount_target: string, used_bytes: int, total_bytes: int}>
     */
    private function parseDfOutput(string $rawOutput): array
    {
        $rows = [];
        $lines = preg_split('/\r?\n/', trim($rawOutput)) ?: [];

        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), 'Filesystem')) {
                continue;
            }

            // POSIX df -P guarantees 6 columns (filesystem, blocks, used, available, capacity, mounted_on)
            // but filesystem may contain whitespace. Use column-aligned parsing.
            $parts = preg_split('/\s+/', trim($line), 6);

            if ($parts === false || count($parts) < 6) {
                continue;
            }

            $filesystem = $parts[0];
            $used = (int) $parts[2];
            $available = (int) $parts[3];
            $mountTarget = $parts[5];

            if ($used < 0 || $available < 0) {
                continue;
            }

            $total = $used + $available;

            if ($total <= 0) {
                continue;
            }

            $rows[] = [
                'filesystem' => $filesystem,
                'mount_target' => $mountTarget,
                'used_bytes' => $used,
                'total_bytes' => $total,
            ];
        }

        return $rows;
    }
}
