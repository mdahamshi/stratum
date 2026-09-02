<?php

namespace App\Services\ConnectionProbe;

/**
 * Parses raw `uname -a` output into the OS and kernel facts.
 *
 * uname -a prints one line with whitespace-separated fields, e.g.
 *   Linux stratum 6.8.0-51-generic #52-Ubuntu SMP ... x86_64 GNU/Linux
 * where field 1 is the operating system name and field 3 is the kernel version.
 */
class OsParser
{
    /**
     * @return array{os: string|null, kernel: string|null}
     */
    public static function parse(string $raw): array
    {
        $fields = preg_split('/\s+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [
            'os' => $fields[0] ?? null,
            'kernel' => $fields[2] ?? null,
        ];
    }
}
