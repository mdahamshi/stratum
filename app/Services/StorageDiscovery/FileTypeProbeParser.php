<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses `stat -c '%F|%n'` output into a path => file-type map.
 *
 * GNU stat prints one `<file type>|<path>` line per argument. Lines are split
 * on the FIRST `|` only, so a path containing `|` survives. Blank and malformed
 * lines (no separator, empty side) are skipped.
 */
class FileTypeProbeParser
{
    /**
     * Parse `stat -c '%F|%n'` output into a path => file-type map.
     *
     * @return array<string, string> path => file type (%F)
     */
    public static function parseAll(string $rawOutput): array
    {
        $map = [];

        foreach (preg_split('/\r?\n/', $rawOutput) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $parts = explode('|', $line, 2);

            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                continue;
            }

            $map[$parts[1]] = $parts[0];
        }

        return $map;
    }
}
