<?php

namespace App\Support;

/**
 * Reduces raw remote command output to a list of non-empty, trimmed lines.
 *
 * Remote commands return plain POSIX/coreutils text that is parsed on the
 * Laravel side (AGENTS.md rule 2). This is the single place the "split on any
 * newline, trim each line, drop the blanks" reduction lives, so every
 * remote-output parser agrees on what a line is (AUD-04-12).
 */
final class OutputLines
{
    /**
     * Split raw output on any newline convention into non-empty trimmed lines.
     *
     * @return list<string>
     */
    public static function nonEmpty(string $output): array
    {
        $lines = preg_split('/\R/', $output);

        if ($lines === false) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }
}
