<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\ExplicitMetadataMatcher;
use App\Services\Classification\UserClassificationCorrectionLookupMatcher;
use Illuminate\Support\Collection;

/**
 * Resolves a StorageItem to a Classification (data_nature, tier, confidence, reason).
 *
 * This is the product's core IP. Resolution order is exactly §3.1 of
 * classification-model.md:
 *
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
 * Phase 2 is being built matcher-by-matcher (docs/build-order.md §2). Steps 1–2
 * (EXPLICIT metadata + EXPLICIT personal correction) are implemented so far;
 * steps 3–5 throw so they can't vacuously pass. §3.1's order is structural:
 * step 2 sits in resolve() in its proper position (after step 1, before
 * steps 3–5), and steps 3–5 share a single throwing seam
 * (resolveRemainingSteps()). A later session lands a matcher by replacing the
 * seam it owns — never a rewrite of resolve(). Each matcher is its own class
 * under App\Services\Classification, following the ConnectionProbe/
 * StorageDiscovery one-concern-per-class pattern.
 */
class ClassificationEngine
{
    public function __construct(
        protected ExplicitMetadataMatcher $explicitMetadataMatcher,
        protected UserClassificationCorrectionLookupMatcher $userClassificationCorrectionLookupMatcher,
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

        // Step 1 — EXPLICIT via app-declared metadata (docker label /
        // .backup-policy file). Both are host facts gathered during discovery.
        $classification = $this->explicitMetadataMatcher->resolve($item);

        if ($classification !== null) {
            return $classification;
        }

        // Step 2 — EXPLICIT via this user's UserClassificationCorrection (path_signature
        // match). Scoped to the current user — the Server's owner, via Server.user_id.
        $currentUserId = $item->relationLoaded('server')
            ? $item->getRelation('server')?->user_id
            : null;

        $classification = $this->userClassificationCorrectionLookupMatcher->resolve(
            $item,
            $userCorrections,
            $currentUserId,
        );

        if ($classification !== null) {
            return $classification;
        }

        // Steps 3–5 (CONFIDENT curated rule table, LIKELY heuristic pattern, UNKNOWN
        // fallback) are not yet implemented in this session. They throw rather than
        // returning a wrong answer; a later session replaces the seam with real matchers.
        return $this->resolveRemainingSteps();
    }

    /**
     * Steps 3–5 (curated CONFIDENT rule table, heuristic LIKELY pattern, UNKNOWN
     * fallback). Deliberately not implemented in this session — a single throwing
     * seam, replaced wholesale by later sessions' matchers in §3.1 order.
     */
    protected function resolveRemainingSteps(): never
    {
        throw new \RuntimeException(
            'ClassificationEngine steps 3–5 (CONFIDENT curated rule table, LIKELY '
            .'heuristic pattern, UNKNOWN fallback) are not yet implemented — later '
            .'Phase 2 checklist items.'
        );
    }
}
