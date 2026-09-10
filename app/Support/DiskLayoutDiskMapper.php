<?php

namespace App\Support;

/**
 * Resolves which backing block device a host path lives on, and which block
 * device Proxmox's vzdump treats as the guest's included (system) disk.
 *
 * This is a purely local, heuristic reader over the raw JSON collected at
 * connection time and stored in `HostFact.disk_layout` (lsblk + findmnt —
 * see `docs/build-order.md` §1.3). Proxmox's live API is explicitly out of
 * v1 scope, so "which disk vzdump backs up" is not read from PVE directly;
 * the largest non-Device-Mapper disk in lsblk is used as the guest's system
 * disk. That is documented rather than automated, and flagged in
 * `docs/build-order.md` §4 as a v1 heuristic.
 */
class DiskLayoutDiskMapper
{
    public const SYSTEM_DISK_METHOD = 'largest_non_dm';

    /**
     * Determine the block device (e.g. `/dev/sda1`) backing the given host
     * path, by walking the findmnt mount table to the deepest mount that
     * contains the path.
     *
     * Returns null when no findmnt entry contains the path (e.g. an unmapped
     * or tmpfs path, or no findmnt data recorded).
     *
     * @param  array<string, mixed>|null  $diskLayout  HostFact.disk_layout
     */
    public static function backingDevice(?array $diskLayout, string $hostPath): ?string
    {
        $filesystems = self::flatten(isset($diskLayout['findmnt']) && is_array($diskLayout['findmnt'])
            ? $diskLayout['findmnt']
            : []);

        $longestMatch = null;
        $longestLength = -1;

        foreach ($filesystems as $entry) {
            $target = (string) ($entry['target'] ?? '');
            $source = (string) ($entry['source'] ?? '');

            if ($target === '' || $source === '') {
                continue;
            }

            if (self::isWithin($target, $hostPath) && strlen(rtrim($target, '/')) > $longestLength) {
                $longestLength = strlen(rtrim($target, '/'));
                $longestMatch = $source;
            }
        }

        return $longestMatch;
    }

    /**
     * Pick the block device Proxmox's vzdump most likely back up — the
     * guest's system disk. v1 heuristic: the largest non-Device-Mapper block
     * device reported by lsblk. Root/partition child entries are excluded so
     * the whole disk (`sda`), not just its root partition, is the candidate.
     *
     * Returns null when lsblk data is missing or contains no qualifying disk.
     *
     * @param  array<string, mixed>  $diskLayout  HostFact.disk_layout
     */
    public static function systemDisk(array $diskLayout): ?string
    {
        $blockdevices = isset($diskLayout['lsblk']) && is_array($diskLayout['lsblk'])
            ? $diskLayout['lsblk']
            : [];

        $largest = null;
        $largestBytes = -1;

        foreach (self::flatten($blockdevices) as $entry) {
            $type = (string) ($entry['type'] ?? '');

            // Only whole disks (not partitions/ROMs/crypt). Device-Mapper
            // snapshots (type 'lvm') and dm-* names are excluded because they
            // are layered virtual devices, not the raw guest disk vzdump sees.
            if ($type !== 'disk' || str_starts_with((string) ($entry['name'] ?? ''), 'dm-')) {
                continue;
            }

            $size = self::lsblkSizeToBytes((string) ($entry['size'] ?? ''));

            if ($size > $largestBytes) {
                $largestBytes = $size;
                $largest = (string) ($entry['name'] ?? '');
            }
        }

        return $largest;
    }

    /**
     * True when the two block devices refer to the same underlying writable
     * storage. Used to compare a path's backing device against the system
     * disk — if the flagged path shares a disk with the one vzdump backs up,
     * the escalation holds.
     *
     * Normalizes by matching on the base disk node: `/dev/sda1` and `/dev/sda`
     * both resolve to the `sda` disk, so a cache on a sub-directory of the
     * root partition correctly matches the system disk.
     */
    public static function samePhysicalDisk(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        return self::baseDiskNode($a) === self::baseDiskNode($b);
    }

    /**
     * Reduce a device path/source to its physical disk node (`sda`), stripping
     * partition numbers and any `dm-` prefix indirection is NOT handled (a dm
     * device is its own node; callers treat it as different from sda).
     */
    private static function baseDiskNode(string $device): string
    {
        $name = basename($device);

        // NVME partition: nvme0n1p2 → strip p2 → nvme0n1
        if (preg_match('/p\d+$/', $name)) {
            return (string) preg_replace('/p\d+$/', '', $name);
        }

        // Regular partition: sda1 → strip 1 → sda
        // But NVME whole disk names (nvme0n1) end in digits that are part
        // of the name, not a partition suffix — leave them alone.
        if (! preg_match('/^nvme\d+n\d+$/', $name)) {
            return (string) preg_replace('/\d+$/', '', $name);
        }

        return $name;
    }

    /**
     * Convert lsblk's human size ("512G", "12.1G") back to bytes for ranking.
     * lsblk -b emits raw bytes, but the JSON fixtures here use human units.
     */
    private static function lsblkSizeToBytes(string $size): int
    {
        if (is_numeric($size)) {
            return (int) $size;
        }

        if (preg_match('/^([0-9.]+)\s*([KMGT]?)$/i', $size, $m)) {
            $value = (float) $m[1];
            $unit = strtoupper($m[2]);

            return (int) round($value * match ($unit) {
                'K' => 1024,
                'M' => 1024 ** 2,
                'G' => 1024 ** 3,
                'T' => 1024 ** 4,
                default => 1,
            });
        }

        return 0;
    }

    /**
     * Flatten any nested JSON tree (findmnt children / lsblk children) into a
     * single list, dropping the children key.
     *
     * @param  array<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $rows): array
    {
        $flat = [];

        foreach ($rows as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $children = is_array($entry['children'] ?? null) ? $entry['children'] : null;
            unset($entry['children']);

            $flat[] = $entry;

            if ($children !== null) {
                array_push($flat, ...self::flatten($children));
            }
        }

        return $flat;
    }

    /**
     * Whether the mount target contains the path (as itself or a descendant).
     */
    private static function isWithin(string $mountTarget, string $path): bool
    {
        $target = rtrim($mountTarget, '/');

        return $path === $target || str_starts_with($path, $target.'/');
    }
}
