<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;

/**
 * Resolution step 5 of §3.1: UNKNOWN — no signal matched
 * (classification-model.md §2.4).
 *
 * The terminal case. Steps 1–4 (EXPLICIT metadata, EXPLICIT personal
 * correction, CONFIDENT curated rule, LIKELY heuristic pattern) have all
 * returned null by the time this runs, and there is no step 6 behind it.
 * Unlike the other four matchers this therefore never returns null — it
 * unconditionally constructs the UNKNOWN/UNRESOLVED Classification, and the
 * engine has no further seam to fall through to.
 *
 * data_nature is UNRESOLVED and tier is UNKNOWN: "no signal on what the data
 * actually is" / "how we determined it: we didn't." At plan time this pair
 * resolves to ASK (backup-model.md §1) and UNKNOWN blocks plan finalization
 * (AGENTS.md rule 7) — nothing is silently included or excluded.
 *
 * Confidence is the fixed authored constant below (see
 * .ai/rules/classification.md "UNKNOWN step 5"). §2.4's UNKNOWN confidence is
 * "informational only (how close it came to tripping a heuristic)". A genuine
 * no-match path tripped nothing, so there is no closeness to measure — any
 * non-zero percentage would be fabricated. 0 is the honest display value:
 * "no signal → no confidence estimate". It is display-only and never gates
 * behavior (AGENTS.md rule 5): UNKNOWN always asks regardless.
 *
 * This matcher is read-only. It does NOT log the resolution or write a
 * UserClassificationCorrection — classification-model.md §5's "what gets
 * logged when the user resolves an UNKNOWN" flow is a separate,
 * not-yet-built session (build-order.md §2), not part of this terminal
 * classification step.
 *
 * The StorageItem parameter is currently unused — a genuine no-signal case
 * needs no facts. It is kept so every §3.1 matcher has the same resolve()
 * shape at the engine's call sites, and so a future
 * "closeness-to-heuristic" measure for §2.4's informative confidence has a
 * known place to read from without changing the signature.
 */
class UnknownFallbackMatcher
{
    /**
     * UNKNOWN confidence. Fixed at 0, documented as non-functional: the §2.4
     * meaning ("how close it came to tripping a heuristic") has nothing to
     * measure for a path that tripped none. Display-only, never gates
     * behavior (AGENTS.md rule 5). See class docblock + .ai/rules.
     */
    private const UNRESOLVED_CONFIDENCE = 0;

    /**
     * Resolve a StorageItem via the terminal UNKNOWN fallback.
     *
     * Always returns a fully-formed (unsaved) Classification at UNKNOWN tier
     * with UNRESOLVED data_nature — never null, never an exception. The
     * engine calls this only after steps 1–4 have each returned null.
     */
    public function resolve(StorageItem $item): Classification
    {
        return new Classification([
            'data_nature' => DataNature::UNRESOLVED,
            'tier' => Tier::UNKNOWN,
            'confidence' => self::UNRESOLVED_CONFIDENCE,
            'reason' => 'UNKNOWN: no signal matched',
        ]);
    }
}
