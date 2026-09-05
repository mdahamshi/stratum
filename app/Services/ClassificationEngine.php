<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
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
 * NOTE: This class is a stub for the Phase 2 test-first session. The tier /
 * data_nature matrix unit tests in tests/Unit/Classification/ lock the contract
 * below; the implementation is filled in by a later Phase 2 session. Do not
 * implement matcher logic here until those tests are the target.
 */
class ClassificationEngine
{
    /**
     * Resolve a storage item to a classification, applying the user's own
     * personal corrections as an EXPLICIT-tier signal (step 2 of §3.1).
     *
     * @param  Collection<int, UserClassificationCorrection>  $userCorrections
     */
    public function resolve(StorageItem $item, Collection $userCorrections): Classification
    {
        throw new \RuntimeException(
            'ClassificationEngine::resolve() is not yet implemented — Phase 2 '
            .'test-first session only. Tests in tests/Unit/Classification/ '
            .'specify the tier/data_nature matrix this must satisfy.'
        );
    }
}
