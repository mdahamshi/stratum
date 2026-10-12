<?php

namespace App\Services\Classification;

/**
 * Shared disposable pattern matching logic for the classification engine.
 *
 * Encapsulates the seven known disposable-data patterns from
 * classification-model.md §2.3 and the strict full-segment matching semantics.
 * Used by both HeuristicPatternMatcher (step 4 resolution) and
 * WithinTierConfidenceAdjuster (corroboration nudge) so the pattern list and
 * matching algorithm exist in exactly one place.
 */
class DisposablePatternMatcher
{
    /**
     * The known disposable-data patterns from classification-model.md §2.3.
     * Each is matched as a strict full path segment against the mount_path;
     * the entry containing '/', '.next/cache', is a two-segment sequence.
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
     * Check if the mount_path matches any disposable pattern.
     *
     * Matching rule — STRICT full-segment equality, never substring: the
     * mount_path is split on '/' and a single-segment pattern (e.g. 'cache')
     * fires only when a complete path segment equals it, so '/app/mycache_data'
     * does NOT match 'cache' ('mycache_data' is not the segment 'cache'). The
     * two-segment pattern '.next/cache' fires when the consecutive segments
     * '.next' then 'cache' appear in the path (e.g. '/app/.next/cache').
     * Patterns match anywhere in the path, not just at the leaf.
     */
    public function matches(string $mountPath): bool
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
     * Get all patterns that match the mount_path.
     *
     * @return list<string>
     */
    public function matchedPatterns(string $mountPath): array
    {
        $segments = array_values(array_filter(
            explode('/', $mountPath),
            static fn (string $segment): bool => $segment !== '',
        ));

        $matched = [];

        foreach (self::DISPOSABLE_PATTERNS as $pattern) {
            $patternSegments = explode('/', $pattern);

            if (count($patternSegments) === 1) {
                if (in_array($pattern, $segments, true)) {
                    $matched[] = $pattern;
                }

                continue;
            }

            if ($this->containsSegmentSequence($segments, $patternSegments)) {
                $matched[] = $pattern;
            }
        }

        return $matched;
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
}
