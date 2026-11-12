<?php

namespace App\Services\Backup;

use App\Support\CommandRedactor;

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
                    'bytes_added' => (int) ($data['data_added'] ?? 0),
                    'total_files' => (int) ($data['total_files_processed'] ?? 0),
                    'total_bytes' => (int) ($data['total_bytes_processed'] ?? 0),
                ];
            }
        }

        return $summary;
    }

    /**
     * Parse restic forget --json output and return pruned snapshot IDs.
     *
     * restic forget --json prints a SINGLE JSON document: an array of
     * ForgetGroup objects, e.g.
     *
     *     [{"tags":[],"host":"x","paths":["..."], "keep":[{...}], "remove":[{...}]}]
     *
     * where each Snapshot object carries "id"/"short_id". With --prune, that
     * forget document is followed by a mixture of prune text and JSON-lines, so
     * we extract only the leading JSON array and collect every remove[].id.
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs` (may mix JSON document + prune output)
     * @return list<string> Pruned snapshot IDs
     */
    public static function parseForgetOutput(string $rawOutput): array
    {
        $document = self::extractFirstJsonArray($rawOutput);
        $groups = $document === null ? [] : json_decode($document, true);

        if (! is_array($groups)) {
            return [];
        }

        $pruned = [];

        foreach ($groups as $group) {
            if (! is_array($group) || ! isset($group['remove']) || ! is_array($group['remove'])) {
                continue;
            }

            foreach ($group['remove'] as $snapshot) {
                if (! is_array($snapshot)) {
                    continue;
                }

                $id = $snapshot['id'] ?? $snapshot['short_id'] ?? null;
                if (is_string($id) && $id !== '') {
                    $pruned[] = $id;
                }
            }
        }

        return array_values(array_unique($pruned));
    }

    /**
     * Extract the first top-level JSON array from a string that may contain
     * trailing non-JSON content (e.g. prune progress after a forget document).
     *
     * Bracket-depth scan, honoring quoted strings so [ ] inside keys/values
     * don't confuse matching. Returns null when no balanced array is found.
     */
    private static function extractFirstJsonArray(string $rawOutput): ?string
    {
        $start = strpos($rawOutput, '[');

        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($rawOutput);

        for ($i = $start; $i < $length; $i++) {
            $char = $rawOutput[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            switch ($char) {
                case '"':
                    $inString = true;
                    break;
                case '[':
                    $depth++;
                    break;
                case ']':
                    $depth--;
                    if ($depth === 0) {
                        return substr($rawOutput, $start, $i - $start + 1);
                    }
                    break;
            }
        }

        return null;
    }

    /**
     * Parse `restic snapshots [id] --json` output and return the snapshot's paths.
     *
     * restic snapshots --json prints a JSON ARRAY of snapshot objects, each with
     * a `paths` array (e.g. ["/srv/jellyfin", "/var/tmp/stratum/1/2/dumps"]).
     * For `restic snapshots <id> --json` the array has a single element.
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs`
     * @return list<string> Restored path roots, in snapshot order.
     */
    public static function parseSnapshotPaths(string $rawOutput): array
    {
        $data = json_decode(trim($rawOutput), true);

        if (! is_array($data) || ! isset($data[0]['paths']) || ! is_array($data[0]['paths'])) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $data[0]['paths']),
            fn (string $path): bool => $path !== '',
        ));
    }

    /**
     * Parse the latest restic --json status line.
     *
     * restic --json emits one JSON object per line. Status lines carry progress
     * fields (percent_done, bytes_done/bytes_restored, total_bytes,
     * files_done/files_restored, total_files). Only the LAST status line is
     * retained; verbose_status, summary, and malformed lines are ignored.
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs` (newline-delimited JSON)
     * @return array{percent_done: float, bytes_done: int, total_bytes: int, files_done: int, total_files: int}|null
     */
    public static function parseLatestStatus(string $rawOutput): ?array
    {
        $latest = null;

        foreach (preg_split('/\r?\n/', trim($rawOutput)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $data = json_decode($line, true);

            if (! is_array($data)) {
                continue;
            }

            if (($data['message_type'] ?? '') !== 'status') {
                continue;
            }

            $bytesDone = $data['bytes_done'] ?? $data['bytes_restored'] ?? 0;
            $filesDone = $data['files_done'] ?? $data['files_restored'] ?? 0;

            $latest = [
                'percent_done' => (float) ($data['percent_done'] ?? 0),
                'bytes_done' => (int) $bytesDone,
                'total_bytes' => (int) ($data['total_bytes'] ?? 0),
                'files_done' => (int) $filesDone,
                'total_files' => (int) ($data['total_files'] ?? 0),
            ];
        }

        return $latest;
    }

    /**
     * Parse `restic stats --mode raw-data --json` output and return total_size.
     *
     * restic stats --mode raw-data --json prints a SINGLE JSON object with:
     *   - total_size (packed size in repo, what we store as stored_bytes)
     *   - total_uncompressed_size
     *   - compression_ratio
     *   - compression_progress
     *   - compression_space_saving
     *   - total_blob_count
     *   - snapshots_count
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs`
     * @return int|null total_size as int when present and int/float/numeric, null otherwise
     */
    public static function parseSnapshotStats(string $rawOutput): ?int
    {
        $data = json_decode(trim($rawOutput), true);

        if (! is_array($data) || ! array_key_exists('total_size', $data)) {
            return null;
        }

        $totalSize = $data['total_size'];

        if ($totalSize === null) {
            return null;
        }

        if (is_int($totalSize) || is_float($totalSize)) {
            return (int) $totalSize;
        }

        if (is_numeric($totalSize)) {
            return (int) $totalSize;
        }

        return null;
    }

    /**
     * Parse docker inspect --format '{{json .State}}' output (basic version).
     *
     * @param  string  $rawOutput  Raw stdout from docker inspect
     * @return array{running: bool, exit_code: int|null}
     */
    public static function parseContainerState(string $rawOutput): array
    {
        $extended = self::parseContainerStateExtended($rawOutput);

        return [
            'running' => $extended['running'],
            'exit_code' => $extended['exit_code'],
        ];
    }

    /**
     * Parse docker inspect --format '{{json .State}}' output (extended with health).
     *
     * @param  string  $rawOutput  Raw stdout from docker inspect
     * @return array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed: bool}
     */
    public static function parseContainerStateExtended(string $rawOutput): array
    {
        $data = json_decode(trim($rawOutput), true);

        if (! is_array($data)) {
            return ['running' => false, 'exit_code' => null, 'health' => null, 'oom_killed' => false];
        }

        $running = (bool) ($data['Running'] ?? false);
        $exitCode = $data['ExitCode'] ?? null;

        if ($exitCode !== null) {
            $exitCode = (int) $exitCode;
        }

        $health = null;
        if (isset($data['Health']) && is_array($data['Health'])) {
            $health = [
                'status' => (string) ($data['Health']['Status'] ?? 'unknown'),
                'failing_streak' => isset($data['Health']['FailingStreak']) ? (int) $data['Health']['FailingStreak'] : null,
                'log' => $data['Health']['Log'] ?? [],
            ];
        }

        $oomKilled = (bool) ($data['OOMKilled'] ?? false);

        return ['running' => $running, 'exit_code' => $exitCode, 'health' => $health, 'oom_killed' => $oomKilled];
    }

    /**
     * Extract the last N kilobytes of stderr/stdout for error reporting.
     *
     * Credential assignments are masked first, then the tail is cut: this tail is
     * persisted into `manifest['error']` and surfaced in email/UI, so a tail that
     * was already stored before the redaction seam existed (ADR 0001) must still
     * be safe on re-display. Redacting before the cut also means a credential
     * cannot be sliced in half by it.
     *
     * @param  string  $output  Raw output
     * @param  int  $maxKb  Maximum kilobytes to return (default 4KB)
     */
    public static function tailErrorOutput(string $output, int $maxKb = 4): string
    {
        $redacted = CommandRedactor::redact($output);

        $maxBytes = $maxKb * 1024;
        $length = strlen($redacted);

        if ($length <= $maxBytes) {
            return $redacted;
        }

        return '...'.substr($redacted, -$maxBytes);
    }

    /**
     * Compose a stored restore/migration failure error that LEADS with the
     * human-readable failure reason instead of restic's high-frequency status
     * JSON flood.
     *
     * restic's status lines are exactly the JSON objects carrying
     * message_type === "status" that ResticJsonParser already classifies; every
     * other non-empty output line is treated as a human-readable reason. The
     * last contiguous run of such non-status lines is taken as the reason (so
     * earlier noise such as startup lines is dropped and the actual failure
     * reason leads). The reason is followed by the redacted raw tail produced
     * by tailErrorOutput() as evidence.
     *
     * When the output contains no non-status, non-empty line at all, the reason
     * states that truthfully: "restic exited without an error message (output
     * was status lines only)".
     *
     * @param  string  $output  Raw output (stdout/stderr or an exception message)
     * @param  int  $maxKb  Maximum kilobytes for the trailing evidence tail (default 4KB)
     */
    public static function failureReason(string $output, int $maxKb = 4): string
    {
        $lines = preg_split('/\r?\n/', $output) ?: [];

        // Find the last contiguous run of non-status, non-empty lines.
        $reasonLines = [];
        $i = count($lines) - 1;

        // Skip trailing empty lines.
        while ($i >= 0 && trim((string) $lines[$i]) === '') {
            $i--;
        }

        // If the tail is a status run, walk back to the preceding non-status run.
        if ($i >= 0 && self::isStatusLine((string) $lines[$i])) {
            while ($i >= 0 && (trim((string) $lines[$i]) === '' || self::isStatusLine((string) $lines[$i]))) {
                $i--;
            }
        }

        while ($i >= 0) {
            $line = (string) $lines[$i];
            if (trim($line) === '' || self::isStatusLine($line)) {
                break;
            }
            array_unshift($reasonLines, trim($line));
            $i--;
        }

        if ($reasonLines === []) {
            $reason = 'restic exited without an error message (output was status lines only)';
        } else {
            $reason = implode("\n", array_map(
                static fn (string $line): string => CommandRedactor::redact($line),
                $reasonLines,
            ));
        }

        $tail = self::tailErrorOutput($output, $maxKb);

        if ($tail === '' || $tail === $reason) {
            return $reason;
        }

        return $reason."\n\n".$tail;
    }

    /**
     * Whether a single output line is a restic status JSON object.
     */
    private static function isStatusLine(string $line): bool
    {
        $line = trim($line);
        if ($line === '') {
            return false;
        }

        $data = json_decode($line, true);

        return is_array($data) && (($data['message_type'] ?? '') === 'status');
    }
}
