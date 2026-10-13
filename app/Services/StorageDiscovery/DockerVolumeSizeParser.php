<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses the Local Volumes section of `docker system df -v` output into a
 * volume-name → byte-count map.
 *
 * `docker system df -v` emits several whitespace-padded tables, each preceded
 * by a `... space usage:` header. Only the "Local Volumes space usage:" table
 * is of interest — its SIZE column is human-readable (`36 B`, `11 MB`,
 * `632.1 kB`) and unlike the Images/Containers tables it is keyed by a name
 * with no whitespace. Rows map the NAME column (first column) to bytes, which
 * is what the Step-2 volume sizing branch matches against
 * `StorageItem.docker_volume_name`.
 *
 * The SIZE format comes from Docker's `units.HumanSizeWithPrecision`, which is
 * base-1024 with lowercase units: `kB` = 1024, `MB` = 1024², `GB` = 1024³, and
 * so on; plain `B` = 1. Fractions are supported (`632.1 kB`, `77.68MB`). Docker
 * always prints a unit (even `0 B`), so a unit suffix is required — that keeps
 * the trailing LINKS column from being misread as a SIZE when a SIZE is absent.
 *
 * Docker's `--format` flag has no effect when `--verbose` is passed, so the
 * default tabular output is the only parseable form (see build-order.md).
 */
class DockerVolumeSizeParser
{
    /**
     * Byte count of the named volume, or null when the output holds no
     * parseable Local Volumes row for it (no section, no NAME match, or an
     * unparseable SIZE).
     */
    public static function parse(string $rawOutput, string $volumeName): ?int
    {
        return self::parseAll($rawOutput)[$volumeName] ?? null;
    }

    /**
     * @return array<string, int>
     */
    public static function parseAll(string $rawOutput): array
    {
        $rows = [];
        $inSection = false;
        $columnHeaderSkipped = false;

        foreach (preg_split('/\r?\n/', trim($rawOutput)) ?: [] as $line) {
            $line = trim($line);

            if (! $inSection) {
                if (str_starts_with($line, 'Local Volumes space usage:')) {
                    $inSection = true;
                }

                continue;
            }

            // A later table (e.g. Build Cache usage:) follows the Local Volumes
            // table in some Docker versions — stop reading at its header.
            if (str_ends_with($line, ' space usage:')) {
                break;
            }

            if ($line === '') {
                continue;
            }

            // The first non-blank line after the section header is the column
            // header (`VOLUME NAME   LINKS   SIZE`); skip it, then read data rows.
            if (! $columnHeaderSkipped) {
                $columnHeaderSkipped = true;

                continue;
            }

            // Volume names never contain whitespace, so the first token is the
            // NAME; the SIZE lives at the tail of the remainder (tabwriter pads
            // columns with whitespace runs that must not be token boundaries).
            $parts = preg_split('/[\s\t]+/', $line, 2);

            if ($parts === false || count($parts) < 2) {
                continue;
            }

            $sizeBytes = self::humanSizeToBytes($parts[1]);

            if ($sizeBytes === null) {
                continue;
            }

            $rows[$parts[0]] = $sizeBytes;
        }

        return $rows;
    }

    private static function humanSizeToBytes(string $tail): ?int
    {
        if (preg_match('/(?:^|[\s\t])([0-9]+(?:\.[0-9]+)?)\s*(kB|MB|GB|TB|PB|kb|mb|gb|tb|pb|B)$/', trim($tail), $matches) !== 1) {
            return null;
        }

        return (int) round((float) $matches[1] * self::unitMultiplier($matches[2]));
    }

    private static function unitMultiplier(string $unit): int
    {
        return match (strtolower($unit)) {
            'b' => 1,
            'kb' => 1024,
            'mb' => 1024 ** 2,
            'gb' => 1024 ** 3,
            'tb' => 1024 ** 4,
            'pb' => 1024 ** 5,
            default => 0,
        };
    }
}
