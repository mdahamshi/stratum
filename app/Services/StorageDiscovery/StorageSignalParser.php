<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses StorageDiscoveryService's Step 3 signal-gathering output.
 *
 * Two commands feed this parser:
 *   - a `find` listing cache/tmp-named directories under the mount
 *     (`-printf '%P\n'` emits paths relative to the mount root), and
 *   - a `printf`-labelled pair of `find ... | wc -l` counts, one line each
 *     (`file_count=123\nrecently_modified=45\n`).
 *
 * Nothing here judges whether a signal means anything — it only turns raw host
 * output into fields the classification engine can read in Phase 2.
 */
class StorageSignalParser
{
    /**
     * Relative cache/tmp directory names discovered under the mount.
     *
     * @return list<string>
     */
    public static function parseCacheDirHits(string $rawOutput): array
    {
        $hits = [];

        foreach (preg_split('/\r?\n/', $rawOutput) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '') {
                $hits[] = $line;
            }
        }

        return $hits;
    }

    /**
     * @return array{file_count: int|null, recently_modified_file_count: int|null}
     */
    public static function parseCounts(string $rawOutput): array
    {
        $counts = [
            'file_count' => null,
            'recently_modified_file_count' => null,
        ];

        $labelsToKeys = [
            'file_count' => 'file_count',
            'recently_modified' => 'recently_modified_file_count',
        ];

        foreach (preg_split('/\r?\n/', $rawOutput) ?: [] as $line) {
            $parts = explode('=', trim($line), 2);

            if (count($parts) !== 2 || ! isset($labelsToKeys[$parts[0]])) {
                continue;
            }

            $value = trim($parts[1]);

            if (ctype_digit($value)) {
                $counts[$labelsToKeys[$parts[0]]] = (int) $value;
            }
        }

        return $counts;
    }

    /**
     * Parse the batched file-count stream (`BATCHED_SIGNAL_COUNTS_COMMAND`, one
     * `%T@|%p` line per file) into per-file records. The epoch mtime keeps the
     * "modified within a day" judgment in PHP, matching the per-item `-mtime -1`
     * semantics without a second remote pass.
     *
     * @return list<array{path: string, modified_at: float}>
     */
    public static function parseFileRecords(string $rawOutput): array
    {
        $records = [];

        foreach (preg_split('/\r?\n/', $rawOutput) ?: [] as $line) {
            $parts = explode('|', trim($line), 2);

            if (count($parts) !== 2 || ! is_numeric($parts[0]) || $parts[1] === '') {
                continue;
            }

            $records[] = ['path' => $parts[1], 'modified_at' => (float) $parts[0]];
        }

        return $records;
    }
}
