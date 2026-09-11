<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses StorageDiscoveryService's Step 4 `.backup-policy` file read.
 *
 * The remote command is `cat <path>/.backup-policy 2>/dev/null || true`, so
 * absence of the file is the normal case and surfaces as empty stdout, never
 * as a failure. parse() returns the trimmed raw content as-is — whether it
 * counts as a valid declaration (`persistent` / `cache`) is a classification
 * judgment, not a discovery judgment.
 */
class BackupPolicyDeclarationParser
{
    /**
     * The trimmed `.backup-policy` file content, or null when the file is
     * absent or empty.
     */
    public static function parse(string $rawOutput): ?string
    {
        $declaration = trim($rawOutput);

        return $declaration === '' ? null : $declaration;
    }

    /**
     * Parse the batched stream from `BATCHED_POLICY_FILE_COMMAND` — a for-loop
     * that echoes a `[P:<path>]` sentinel before each `cat` — back into one
     * section per path, in loop order. Each section's declaration follows the
     * exact semantics of parse() (trimmed, null when absent/empty).
     *
     * @return list<array{path: string, declaration: string|null}>
     */
    public static function parseBatched(string $rawOutput): array
    {
        $sections = [];
        $currentPath = null;
        $buffer = [];

        foreach (preg_split('/\r?\n/', $rawOutput) ?: [] as $line) {
            $matches = [];

            if (preg_match('/^\[P:(.*)\]$/', $line, $matches) === 1 && $matches[1] !== '') {
                if ($currentPath !== null) {
                    $sections[] = self::section($currentPath, implode("\n", $buffer));
                }

                $currentPath = $matches[1];
                $buffer = [];

                continue;
            }

            if ($currentPath !== null) {
                $buffer[] = $line;
            }
        }

        if ($currentPath !== null) {
            $sections[] = self::section($currentPath, implode("\n", $buffer));
        }

        return $sections;
    }

    /**
     * @return array{path: string, declaration: string|null}
     */
    private static function section(string $path, string $rawContent): array
    {
        return ['path' => $path, 'declaration' => self::parse($rawContent)];
    }
}
