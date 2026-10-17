<?php

namespace App\Services\Backup;

/**
 * Parse `restic check --read-data` plain-text output.
 *
 * restic check has NO --json mode. The parser consumes the raw text stream.
 *
 * Classification:
 * - passed: exit code 0 AND no 'Fatal:' summary lines AND the output carries
 *   recognizable restic check structure
 * - failed: otherwise (including empty/unparseable output)
 *
 * Extracts restic pack/blob token IDs from error lines (tokens matching
 * `data/[0-9a-f]+` style references), plus an integer errors count.
 */
final class ResticCheckOutputParser
{
    /**
     * Parse restic check --read-data output.
     *
     * @param  string  $rawOutput  Raw stdout from `docker logs` (plain text, not JSON)
     * @param  int  $exitCode  Container exit code
     */
    public static function parse(string $rawOutput, int $exitCode): ResticCheckResult
    {
        $trimmed = trim($rawOutput);

        // Empty output is not a clean check: nothing confirmed the data survived.
        if ($trimmed === '') {
            return ResticCheckResult::failed(0, []);
        }

        $lines = preg_split('/\r?\n/', $trimmed);
        if ($lines === false) {
            $lines = [];
        }

        // Count error lines (lines indicating actual problems)
        // Exclude progress lines and success lines like "no errors were found"
        $errorLines = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            // Skip progress lines like "[0:00] 100.00%  2 / 2 packs"
            if (preg_match('/^\[\d+:\d+\]\s+\d+\.?\d*%\s+\d+\s+\/\s+\d+/', $line)) {
                continue;
            }

            // Skip success indicator
            if (stripos($line, 'no errors were found') !== false) {
                continue;
            }

            // Count lines that look like actual errors
            if (
                stripos($line, 'error') !== false
                || stripos($line, 'failed') !== false
                || stripos($line, 'fatal') !== false
                || stripos($line, 'does not exist') !== false
                || stripos($line, 'no such file') !== false
                || stripos($line, 'key not found') !== false
            ) {
                $errorLines[] = $line;
            }
        }

        $errorsCount = count($errorLines);

        // Bounded, scrubbed tail of the matched error lines: the run row must be
        // diagnosable without ever persisting raw remote output or a credential.
        // Same redaction seam (ADR-0001) every other persisted error tail uses.
        $sampleErrorLines = [];
        foreach (array_slice($errorLines, 0, 5) as $errorLine) {
            $sampleErrorLines[] = ResticJsonParser::tailErrorOutput($errorLine);
        }

        // Extract token IDs from all lines (not just error lines)
        // Matches both:
        //   pack e38faf06059f974090e0f094d6146173970e3ffdb94f418f8c71ebebe4c9fe59: does not exist
        //   Load(<data/e38faf0605>, 0, 0) failed: ...
        //   Load(<data/df905a51b5>, 291, 29558) failed: Key not found
        $tokenIds = [];
        $tokenPattern = '/(?:pack\s+|data\/)([0-9a-f]{8,})/i';

        foreach ($lines as $line) {
            if (preg_match_all($tokenPattern, $line, $matches)) {
                foreach ($matches[1] as $token) {
                    // Normalize to lowercase
                    $tokenIds[] = strtolower($token);
                }
            }
        }

        // Check for Fatal: summary line (indicates overall failure)
        $hasFatal = false;
        foreach ($lines as $line) {
            if (stripos(trim($line), 'fatal:') === 0) {
                $hasFatal = true;
                break;
            }
        }

        // Classification per spec: exit code 0 AND no 'Fatal:' summary lines -> passed
        $passed = ($exitCode === 0 && ! $hasFatal);

        // Empty/unparseable output (no recognizable restic check structure) -> failed
        // Heuristic: valid restic check output contains at least one of these markers
        $hasResticMarkers = false;
        foreach ($lines as $line) {
            if (
                stripos($line, 'check') !== false
                || stripos($line, 'pack') !== false
                || stripos($line, 'snapshot') !== false
                || stripos($line, 'repository') !== false
                || stripos($line, 'load') !== false
                || stripos($line, 'data/') !== false
            ) {
                $hasResticMarkers = true;
                break;
            }
        }

        if (! $hasResticMarkers) {
            $passed = false;
        }

        if ($passed) {
            return ResticCheckResult::passed();
        }

        return ResticCheckResult::failed($errorsCount, $tokenIds, $sampleErrorLines);
    }
}
