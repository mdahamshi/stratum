<?php

namespace App\Services\Backup;

/**
 * Parses restic --json output and docker container state JSON.
 *
 * Pure functions — no I/O, no executor calls.
 */
class ResticJsonParser
{
    /**
     * Parse restic --json line stream and return the final summary message.
     *
     * restic --json emits one JSON object per line. The last message with
     * message_type === "summary" contains the snapshot stats we need.
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs` (newline-delimited JSON)
     * @return array{snapshot_id: string, files_new: int, bytes_added: int, total_files: int, total_bytes: int}|null
     */
    public static function parseResticSummary(string $rawOutput): ?array
    {
        $summary = null;

        foreach (preg_split('/\r?\n/', trim($rawOutput)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $data = json_decode($line, true);

            if (! is_array($data)) {
                continue;
            }

            // We only care about the final summary message
            if (($data['message_type'] ?? '') === 'summary') {
                $summary = [
                    'snapshot_id' => (string) ($data['snapshot_id'] ?? ''),
                    'files_new' => (int) ($data['files_new'] ?? 0),
                    'bytes_added' => (int) ($data['bytes_added'] ?? 0),
                    'total_files' => (int) ($data['total_files'] ?? 0),
                    'total_bytes' => (int) ($data['total_bytes'] ?? 0),
                ];
            }
        }

        return $summary;
    }

    /**
     * Parse docker inspect --format '{{json .State}}' output.
     *
     * @param  string  $rawOutput  Raw stdout from docker inspect
     * @return array{running: bool, exit_code: int|null}
     */
    public static function parseContainerState(string $rawOutput): array
    {
        $data = json_decode(trim($rawOutput), true);

        if (! is_array($data)) {
            return ['running' => false, 'exit_code' => null];
        }

        $running = (bool) ($data['Running'] ?? false);
        $exitCode = $data['ExitCode'] ?? null;

        if ($exitCode !== null) {
            $exitCode = (int) $exitCode;
        }

        return ['running' => $running, 'exit_code' => $exitCode];
    }

    /**
     * Extract the last N kilobytes of stderr/stdout for error reporting.
     *
     * @param  string  $output  Raw output
     * @param  int  $maxKb  Maximum kilobytes to return (default 4KB)
     */
    public static function tailErrorOutput(string $output, int $maxKb = 4): string
    {
        $maxBytes = $maxKb * 1024;
        $length = strlen($output);

        if ($length <= $maxBytes) {
            return $output;
        }

        return '...'.substr($output, -$maxBytes);
    }
}
