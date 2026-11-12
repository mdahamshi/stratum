<?php

namespace App\Support;

/**
 * Parses the Available column of `df -Pk` output (1K blocks) into bytes.
 *
 * Remote commands return plain POSIX/coreutils text that is parsed on the
 * Laravel side (AGENTS.md rule 2). This is the single place the df-output
 * available-bytes reduction lives, so every caller (restore path and
 * verification scratch-space gate) agrees on the parsing (AUD-04).
 */
final class DfOutputParser
{
    /**
     * Parse the Available column of `df -Pk` output (1K blocks) into bytes.
     *
     * @return int|null Null when the output carries no usable row.
     */
    public static function parseAvailableBytes(string $stdout): ?int
    {
        $lines = OutputLines::nonEmpty($stdout);
        $line = end($lines);

        if ($line === false) {
            return null;
        }

        // Filesystem 1024-blocks Used Available Capacity Mounted-on
        $fields = preg_split('/\s+/', $line);

        if ($fields === false || count($fields) < 4 || ! is_numeric($fields[3])) {
            return null;
        }

        return ((int) $fields[3]) * 1024;
    }
}
