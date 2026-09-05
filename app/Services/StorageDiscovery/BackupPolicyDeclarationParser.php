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
}
