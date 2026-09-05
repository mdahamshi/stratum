<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;

/**
 * Resolution step 4 of §3.1: LIKELY via generic heuristic pattern
 * (classification-model.md §2.3).
 *
 * Fires when either of two independent signals is present — the "no app
 * identified" fallback tier, with no app-identity awareness at all:
 *
 *   (a) the mount_path contains a segment matching a known disposable-data
 *       pattern (cache, tmp, .cache, node_modules, __pycache__, build,
 *       .next/cache); or
 *   (b) StorageItem.is_tmpfs is true — a tmpfs mount is ephemeral by
 *       construction (Docker never persists it across container removal), the
 *       "strong independent signal" of §2.3.
 *
 * Matching rule for (a) — STRICT full-segment equality, never substring: the
 * mount_path is split on '/' and a single-segment pattern (e.g. 'cache')
 * fires only when a complete path segment equals it, so '/app/mycache_data'
 * does NOT match 'cache' ('mycache_data' is not the segment 'cache'). The
 * two-segment pattern '.next/cache' fires when the consecutive segments
 * '.next' then 'cache' appear in the path (e.g. '/app/.next/cache'). Patterns
 * match anywhere in the path, not just at the leaf: a bind mount at
 * '/mnt/hd/cache' is cache-shaped whether the cache directory sits at the
 * root or the leaf.
 *
 * tmpfs alone (b) fires LIKELY without a name-pattern corroboration — the
 * data_nature choice (DERIVED), the tmpfs-alone interpretation, and the
 * confidence scheme are documented in .ai/rules/classification.md.
 *
 * This matcher never touches curated rules (step 3), personal corrections
 * (step 2), or app-declared metadata (step 1) — those resolve before this
 * runs. It judges only facts StorageItem already carries (mount_path,
 * is_tmpfs); it never re-runs discovery or re-derives the mount type
 * (architecture.md's discovery/classification boundary).
 *
 * The §3 corroboration mechanism (many small, frequently-modified files under
 * a cache-like path nudging confidence up within LIKELY) is deliberately NOT
 * implemented here: nothing in build-order.md's "LIKELY matcher" item calls
 * for it, and it needs thresholds ("many", "small", "frequently") that belong
 * to a separate within-tier confidence-adjustment pass, not this matcher's
 * signal firing. StorageItem.file_count / recently_modified_file_count /
 * cache_dir_hits are the raw facts that adjustment would read.
 */
class HeuristicPatternMatcher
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
     * LIKELY confidence band (classification-model.md §2.3: "Base confidence
     * 50–75%"). These are authored constants — the LIKELY analogue of
     * CuratedRuleMatcher's per-rule curated values — assigned per signal set
     * and never recomputed from path shape, and never used to influence tier
     * or data_nature (AGENTS.md rule 5). Contract-tested to stay in band in
     * HeuristicPatternMatcherTest.
     */
    private const PATTERN_ONLY_CONFIDENCE = 60;

    private const TMPFS_ONLY_CONFIDENCE = 65;

    private const PATTERN_AND_TMPFS_CONFIDENCE = 75;

    /**
     * Attempt to resolve a StorageItem via the generic heuristic patterns.
     *
     * Returns a fully-formed (unsaved) Classification at LIKELY tier with
     * DERIVED data_nature when the path shape or mount type signals
     * disposable data, or null when neither signal fires — the engine
     * continues to the step-5 (UNKNOWN) seam.
     */
    public function resolve(StorageItem $item): ?Classification
    {
        $patternHits = $this->matchedPathPatterns($item->mount_path);
        $isTmpfs = $item->is_tmpfs === true;

        if ($patternHits === null && ! $isTmpfs) {
            return null;
        }

        return new Classification([
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::LIKELY,
            'confidence' => $patternHits !== null && $isTmpfs
                ? self::PATTERN_AND_TMPFS_CONFIDENCE
                : ($isTmpfs ? self::TMPFS_ONLY_CONFIDENCE : self::PATTERN_ONLY_CONFIDENCE),
            'reason' => $this->reasonFor($patternHits, $isTmpfs),
        ]);
    }

    /**
     * The §2.3 patterns that fire for a mount_path, as a comma-joined list
     * (the raw signal embedded in the reason), or null when none match.
     *
     * @see class docblock for the strict full-segment matching rule.
     */
    private function matchedPathPatterns(string $mountPath): ?string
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

        return $matched === [] ? null : implode(', ', $matched);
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
     * The reason string, following the established "TIER via SOURCE: raw
     * signal" convention. Source is 'heuristic pattern' and/or 'tmpfs mount
     * type', embedding the exact patterns that fired (e.g. 'cache' or
     * 'tmp, cache') — the raw signal, mirroring how CONFIDENT embeds the
     * actual rule match rather than only the resolved tier.
     */
    private function reasonFor(?string $patternHits, bool $isTmpfs): string
    {
        $signals = [];

        if ($patternHits !== null) {
            $signals[] = 'heuristic pattern: '.$patternHits;
        }

        if ($isTmpfs) {
            $signals[] = 'tmpfs mount type';
        }

        return 'LIKELY via '.implode('; ', $signals);
    }
}
