<?php

namespace App\Services\StorageDiscovery;

/**
 * Decides whether a discovered mount lives on a tmpfs filesystem.
 *
 * Two independent sources feed the answer:
 *   - Docker's own mount type from `docker inspect` (`tmpfs` mounts are
 *     ephemeral by construction and have no host-side path), and
 *   - the host's `HostFact.disk_layout.findmnt` table, which catches bind
 *     mounts of a host tmpfs (e.g. `--mount type=bind,source=/dev/shm`) — the
 *     Docker type for those is "bind", but the backing filesystem is tmpfs
 *     either way.
 *
 * This is purely a mount-type fact. Whether tmpfs implies anything about what
 * the data is, and how much to trust that inference, is classification (Phase
 * 2) territory — not this service's.
 */
class MountTypeDetector
{
    /**
     * @param  array<int, mixed>|null  $findmntFilesystems  HostFact.disk_layout['findmnt'] (raw findmnt -J `.filesystems` entries)
     */
    public static function detect(string $dockerMountType, string $hostPath, ?array $findmntFilesystems): bool
    {
        if (strtolower($dockerMountType) === 'tmpfs') {
            return true;
        }

        if ($hostPath === '' || $findmntFilesystems === null) {
            return false;
        }

        foreach (self::flatten($findmntFilesystems) as $entry) {
            if (($entry['fstype'] ?? '') === 'tmpfs'
                && self::isWithin((string) ($entry['target'] ?? ''), $hostPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Flatten findmnt's nested mount hierarchy into a single list.
     *
     * @param  array<int, mixed>  $filesystems
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $filesystems): array
    {
        $flat = [];

        foreach ($filesystems as $entry) {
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

    private static function isWithin(string $mountTarget, string $path): bool
    {
        if ($mountTarget === '') {
            return false;
        }

        $target = rtrim($mountTarget, '/');

        if ($target === '') {
            return str_starts_with($path, '/');
        }

        return $path === $target || str_starts_with($path, $target.'/');
    }
}
