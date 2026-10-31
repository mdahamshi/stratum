<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\CuratedRuleMatcher;
use App\Services\Classification\ExplicitMetadataMatcher;
use App\Services\Classification\HeuristicPatternMatcher;
use App\Services\Classification\NotBackablePathMatcher;
use App\Services\Classification\UnknownFallbackMatcher;
use App\Services\Classification\UserClassificationCorrectionLookupMatcher;
use Illuminate\Support\Collection;

/**
 * Resolves a StorageItem to a Classification (data_nature, tier, confidence, reason).
 *
 * This is the product's core IP. Resolution order is exactly §3.1 of
 * classification-model.md:
 *
 *   0. EXPLICIT  — NOT_BACKABLE host fact (is_not_backable: device/socket/pipe/single-file bind mount)
 *   1. EXPLICIT  — app-declared metadata (docker label / .backup-policy file)
 *   2. EXPLICIT  — this user's own UserClassificationCorrection (path_signature match)
 *   3. CONFIDENT — curated rule table (config/classification_rules.php)
 *   4. LIKELY    — generic heuristic pattern (cache/tmp/tmpfs, etc.)
 *   5. UNKNOWN   — no signal, always ask
 *
 * A higher-priority signal always wins over a lower one for the same path.
 * The returned Classification models the resolution; it is not persisted here —
 * persisting a Classification row is a separate concern.
 *
 * Phase 2's matchers are all landed (docs/build-order.md §2). §3.1's order is
 * structural: each of the six steps is a real matcher call in resolve() in
 * its proper position (step 0, then step 1, then step 2, then step 3, then
 * step 4, then step 5), and resolve() has no throwing seams left — step 5 (the UNKNOWN
 * fallback) is the terminal case, an unconditional return that never returns
 * null. Each matcher is its own class under App\Services\Classification,
 * following the ConnectionProbe/StorageDiscovery one-concern-per-class
 * pattern.
 */
class ClassificationEngine
{
    public function __construct(
        protected NotBackablePathMatcher $notBackablePathMatcher,
        protected ExplicitMetadataMatcher $explicitMetadataMatcher,
        protected UserClassificationCorrectionLookupMatcher $userClassificationCorrectionLookupMatcher,
        protected CuratedRuleMatcher $curatedRuleMatcher,
        protected HeuristicPatternMatcher $heuristicPatternMatcher,
        protected UnknownFallbackMatcher $unknownFallbackMatcher,
    ) {}

    /**
     * Resolve a storage item to a classification, applying the user's own
     * personal corrections as an EXPLICIT-tier signal (step 2 of §3.1).
     *
     * @param  Collection<int, UserClassificationCorrection>  $userCorrections
     */
    public function resolve(StorageItem $item, Collection $userCorrections): Classification
    {
        if ($item->is_stale) {
            throw new \RuntimeException(
                'Cannot classify a stale StorageItem — its mount is no longer '
                .'present; re-run discovery before classifying.'
            );
        }

        // Step 0 — NOT_BACKABLE via host fact (is_not_backable). A device node /
        // socket / single-file bind-mount root can never be copied, so it must
        // win over an app-declared docker label or .backup-policy declaration.
        // Resolves at EXPLICIT tier — same tier as step 1, but higher precedence.
        $classification = $this->notBackablePathMatcher->resolve($item);

        if ($classification !== null) {
            return $classification;
        }

        // Step 1 — EXPLICIT via app-declared metadata (docker label /
        // .backup-policy file). Both are host facts gathered during discovery.
        $classification = $this->explicitMetadataMatcher->resolve($item);

        if ($classification !== null) {
            return $classification;
        }

        // Step 2 — EXPLICIT via this user's UserClassificationCorrection (path_signature
        // match). Scoped to the current user — the Server's owner, via Server.user_id.
        // A personal correction wins on data_nature, tier (EXPLICIT), confidence (100),
        // and reason, but it does NOT override a curated rule's subpath excludes: when
        // the same item also matches a curated rule carrying `exclude_subpaths`, those
        // excludes carry over onto the correction-derived classification so a user's
        // nature correction can never silently drop a curated exclude.
        $currentUserId = $item->relationLoaded('server')
            ? $item->getRelation('server')?->user_id
            : null;

        $classification = $this->userClassificationCorrectionLookupMatcher->resolve(
            $item,
            $userCorrections,
            $currentUserId,
        );

        if ($classification !== null) {
            $curated = $this->curatedRuleMatcher->resolve($item);

            if ($curated !== null && $curated->excludes !== null) {
                $classification->excludes = $curated->excludes;
            }

            return $classification;
        }

        // Step 3 — CONFIDENT via the curated rule table
        // (config/classification_rules.php). Matches the detected app slug +
        // mount_path against curated entries; data_nature comes directly from
        // the matched rule, never inferred here.
        $classification = $this->curatedRuleMatcher->resolve($item);

        if ($classification !== null) {
            return $classification;
        }

        // Step 4 — LIKELY via generic heuristic pattern. Two independent
        // signals (classification-model.md §2.3): a mount_path segment
        // matching a known disposable-data pattern, or a tmpfs mount type.
        // Either alone fires; neither one touches curated rules, corrections,
        // or app metadata — those resolved above.
        $classification = $this->heuristicPatternMatcher->resolve($item);

        if ($classification !== null) {
            return $classification;
        }

        // Step 5 — UNKNOWN fallback (classification-model.md §2.4). Terminal:
        // steps 1–4 all returned null, no other signal exists, and there is no
        // step 6 to fall through to. Unconditionally resolve to a real
        // UNKNOWN/UNRESOLVED Classification — never a non-answer, never an
        // error. This matcher only logs/writes when a *user* later resolves
        // the UNKNOWN (§5), which is a separate, not-yet-built flow.
        return $this->unknownFallbackMatcher->resolve($item);
    }
}
