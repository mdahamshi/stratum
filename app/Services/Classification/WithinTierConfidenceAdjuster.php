<?php

namespace App\Services\Classification;

use App\Enums\Tier;
use App\Models\StorageItem;

/**
 * Within-tier corroborating confidence nudge (display-only).
 *
 * Implements the "corroborating" mechanism from classification-model.md §3:
 * many small, frequently-modified files under a path matching a cache-like
 * pattern nudges the displayed confidence up within the LIKELY band.
 *
 * Hard constraints (AGENTS.md rules 4-5):
 * - Never changes tier or data_nature, and never changes behavior.
 *   Only a real rule match promotes a tier.
 * - Never leaves the LIKELY band (50-75). Heuristic LIKELY confidences
 *   are 60/65/75; the corrected display value must never reach 85+
 *   (the CONFIDENT floor).
 * - Pure logic, no DB reads beyond what the caller passes in.
 *
 * This is a display-only adjustment. The underlying Classification.confidence
 * column is never modified — only the rendered value changes.
 */
class WithinTierConfidenceAdjuster
{
    /**
     * The disposable path segment patterns from HeuristicPatternMatcher::DISPOSABLE_PATTERNS.
     * Mirrors the strict full-segment matching semantics without duplicating logic.
     *
     * @var list<string>
     */
    private const DISPOSABLE_PATTERNS = [
        'cache',
        'tmp',
        '.cache',
        'node_modules',
        '__pycache__',
        'build',
        '.next/cache',
    ];

    /**
     * Adjust the displayed confidence for a LIKELY classification based on
     * corroborating file-level signals.
     *
     * @param  int  $confidence  The base confidence from the Classification row
     * @return int The display confidence, nudged within the LIKELY band
     */
    public function adjust(StorageItem $item, Tier $tier, int $confidence): int
    {
        if ($tier !== Tier::LIKELY) {
            return $confidence;
        }

        if (! $this->mountPathMatchesDisposablePattern($item->mount_path)) {
            return $confidence;
        }

        $hasCacheDirHits = $this->hasCacheDirHits($item);
        $hasFileCountSignal = $this->hasFileCountSignal($item);

        if (! $hasCacheDirHits && ! $hasFileCountSignal) {
            return $confidence;
        }

        $nudge = 0;

        if ($hasCacheDirHits && $hasFileCountSignal) {
            $nudge = 10;
        } elseif ($hasCacheDirHits || $hasFileCountSignal) {
            $nudge = 5;
        }

        return min(75, $confidence + $nudge);
    }

    /**
     * Check if the mount_path matches any of the disposable patterns.
     * Uses the same strict full-segment matching as HeuristicPatternMatcher.
     */
    private function mountPathMatchesDisposablePattern(string $mountPath): bool
    {
        $segments = array_values(array_filter(
            explode('/', $mountPath),
            static fn (string $segment): bool => $segment !== '',
        ));

        foreach (self::DISPOSABLE_PATTERNS as $pattern) {
            $patternSegments = explode('/', $pattern);

            if (count($patternSegments) === 1) {
                if (in_array($pattern, $segments, true)) {
                    return true;
                }

                continue;
            }

            if ($this->containsSegmentSequence($segments, $patternSegments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the path's segments contain the pattern's segments consecutively.
     *
     * @param  list<string>  $segments
     * @param  list<string>  $patternSegments
     */
    private function containsSegmentSequence(array $segments, array $patternSegments): bool
    {
        $segmentCount = count($segments);
        $patternCount = count($patternSegments);

        for ($start = 0; $start <= $segmentCount - $patternCount; $start++) {
            if (array_slice($segments, $start, $patternCount) === $patternSegments) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the item has non-empty cache_dir_hits.
     */
    private function hasCacheDirHits(StorageItem $item): bool
    {
        $hits = $item->cache_dir_hits;

        return is_array($hits) && $hits !== [];
    }

    /**
     * Check if the item has the file-count corroboration signal:
     * file_count >= 50 AND recently_modified_file_count >= 10.
     */
    private function hasFileCountSignal(StorageItem $item): bool
    {
        $fileCount = $item->file_count;
        $recentCount = $item->recently_modified_file_count;

        return is_int($fileCount) && $fileCount >= 50
            && is_int($recentCount) && $recentCount >= 10;
    }
}
