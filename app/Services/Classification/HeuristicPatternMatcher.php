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
 * Matching rule for (a): the `cache` pattern is matched case-insensitively
 * as a substring of any path segment, so `docker-cache`, `mycache_data`, and
 * `Cache` all fire. The other six patterns keep strict full-segment equality:
 * `/app/tmpdata` does NOT match `tmp`. The two-segment pattern `.next/cache`
 * fires when the consecutive segments `.next` then `cache` appear in the path
 * (e.g. '/app/.next/cache'). Patterns match anywhere in the path, not just at
 * the leaf: a bind mount at '/mnt/hd/cache' is cache-shaped whether the cache
 * directory sits at the root or the leaf. A false positive only surfaces an
 * ASK prompt at plan-build time — never a silent exclusion.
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

    public function __construct(
        private readonly DisposablePatternMatcher $disposablePatterns = new DisposablePatternMatcher,
    ) {}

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
        $matchedPatterns = $this->disposablePatterns->matchedPatterns($item->mount_path);

        if ($item->host_path !== null) {
            $matchedPatterns = array_values(array_unique(array_merge(
                $matchedPatterns,
                $this->disposablePatterns->matchedPatterns($item->host_path),
            )));
        }

        $isTmpfs = $item->is_tmpfs === true;

        if ($matchedPatterns === [] && ! $isTmpfs) {
            return null;
        }

        $patternHits = $matchedPatterns === [] ? null : implode(', ', $matchedPatterns);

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
