<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses `du -sb <path>` output into byte counts.
 *
 * GNU du prints one `<bytes>\t<path>` line per argument; a single-path call
 * emits exactly one line. parse() reads the leading integer of the first line
 * (what StorageDiscoveryService needs for one path per command), while
 * parseAll() maps every line for multi-path fixtures.
 */
class DuSizeParser
{
    /**
     * Byte count of the first data line, or null when the output holds no
     * parseable size (e.g. the path vanished between inspection and du, or the
     * command never ran).
     */
    public static function parse(string $rawOutput): ?int
    {
        return self::parseLines($rawOutput)[0]['size_bytes'] ?? null;
    }

    /**
     * @return list<array{path: string, size_bytes: int}>
     */
    public static function parseAll(string $rawOutput): array
    {
        return self::parseLines($rawOutput);
    }

    /**
     * @return list<array{path: string, size_bytes: int}>
     */
    private static function parseLines(string $rawOutput): array
    {
        $rows = [];

        foreach (preg_split('/\r?\n/', trim($rawOutput)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = preg_split('/[\s\t]+/', trim($line), 2);

            if ($parts === false || $parts === [] || ! ctype_digit($parts[0])) {
                continue;
            }

            $rows[] = [
                'path' => $parts[1] ?? '',
                'size_bytes' => (int) $parts[0],
            ];
        }

        return $rows;
    }
}
