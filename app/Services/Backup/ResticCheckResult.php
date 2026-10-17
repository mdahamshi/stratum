<?php

namespace App\Services\Backup;

/**
 * Result of parsing `restic check --read-data` output.
 *
 * Classification:
 * - passed: exit code 0 AND no 'Fatal:' summary lines
 * - failed: otherwise
 *
 * Extracts restic pack/blob token IDs from error lines (tokens matching
 * `data/[0-9a-f]+` style references), plus an integer errors count.
 */
final class ResticCheckResult
{
    /**
     * @param  list<string>  $damagedTokenIds  Unique pack/blob token IDs extracted from error lines
     * @param  list<string>  $sampleErrorLines  Bounded, scrubbed tail of matched error lines
     */
    private function __construct(
        public readonly bool $passed,
        public readonly int $errorsCount,
        public readonly array $damagedTokenIds,
        public readonly array $sampleErrorLines = [],
    ) {}

    public static function passed(): self
    {
        return new self(true, 0, [], []);
    }

    /**
     * @param  iterable<string>  $damagedTokenIds
     * @param  iterable<string>  $sampleErrorLines
     */
    public static function failed(int $errorsCount, iterable $damagedTokenIds, iterable $sampleErrorLines = []): self
    {
        $tokenIds = is_array($damagedTokenIds) ? $damagedTokenIds : iterator_to_array($damagedTokenIds);
        $sampleLines = is_array($sampleErrorLines) ? $sampleErrorLines : iterator_to_array($sampleErrorLines);

        return new self(false, $errorsCount, array_values(array_unique($tokenIds)), array_values($sampleLines));
    }

    /**
     * The unique pack/blob token IDs that appeared in error lines.
     *
     * Matches both local damaged-pack shapes (e.g., `pack e38faf06...`)
     * and S3-incident shapes (e.g., `Load(<data/df905a51b5>, ...)`).
     *
     * @return list<string>
     */
    public function damagedTokenIds(): array
    {
        return $this->damagedTokenIds;
    }
}
