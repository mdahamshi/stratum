<?php

namespace App\Services\ConnectionProbe;

/**
 * Combines raw block-device and mount-point output into the host's disk layout.
 *
 * Three raw sources feed the single HostFact.disk_layout JSON column:
 *   - `lsblk -J`   -> block devices (the `.blockdevices` array, stored verbatim)
 *   - `findmnt -J` -> the mount table (the `.filesystems` array, stored verbatim)
 *   - `df -h`      -> filesystem usage, which is plain text and parsed row-wise,
 *                     since df has no JSON mode.
 *
 * Full isn't folded in here — df usage genuinely is disk layout, but raw JSON for
 * the first two is kept verbatim so downstream readers see the real device tree
 * and mount hierarchy rather than a lossy re-derivation.
 */
class DiskLayoutParser
{
    /**
     * @return array{lsblk: array<int, mixed>, findmnt: array<int, mixed>, df: list<array{filesystem: string, size: string, used: string, avail: string, use_percent: string, mounted_on: string}>}
     */
    public static function parse(string $lsblkRaw, string $findmntRaw, string $dfRaw): array
    {
        return [
            'lsblk' => self::jsonArray($lsblkRaw, 'blockdevices'),
            'findmnt' => self::jsonArray($findmntRaw, 'filesystems'),
            'df' => self::parseDf($dfRaw),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function jsonArray(string $raw, string $key): array
    {
        $data = json_decode(trim($raw), true);

        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /**
     * @return list<array{filesystem: string, size: string, used: string, avail: string, use_percent: string, mounted_on: string}>
     */
    private static function parseDf(string $raw): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = preg_split('/\s+/', trim($line)) ?: [];

            if ($parts === [] || str_starts_with($parts[0], 'Filesystem')) {
                continue;
            }

            // df -h columns: Filesystem Size Used Avail Use% Mounted on
            // The mount point may itself contain spaces, so join everything after
            // the fifth token back together.
            if (count($parts) < 6) {
                continue;
            }

            $rows[] = [
                'filesystem' => $parts[0],
                'size' => $parts[1],
                'used' => $parts[2],
                'avail' => $parts[3],
                'use_percent' => $parts[4],
                'mounted_on' => implode(' ', array_slice($parts, 5)),
            ];
        }

        return $rows;
    }
}
