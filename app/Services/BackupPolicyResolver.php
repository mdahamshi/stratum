<?php

namespace App\Services;

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;

/**
 * Pure-function resolver: maps a (data_nature, tier) pair to a backup Policy.
 *
 * See backup-model.md §1 for the full table. The result is never persisted as a
 * separate "recommendation" entity — it's computed fresh at plan-build time and
 * stored only as BackupPlanItem.policy (architecture rule 6).
 */
class BackupPolicyResolver
{
    /**
     * Resolve the backup policy for a given data_nature and tier combination.
     *
     * Full table (backup-model.md §1):
     *
     *   PERSISTENT    + any tier   → REQUIRED
     *   DERIVED       + CONFIDENT  → EXCLUDE
     *   DERIVED       + LIKELY     → ASK
     *   REGENERATABLE + CONFIDENT  → REVIEW
     *   REGENERATABLE + LIKELY     → ASK
     *   UNRESOLVED    + any tier   → ASK
     *   NOT_BACKABLE  + any tier   → EXCLUDE
     *
     * Inferred rows (see backup-model.md §1 for rationale):
     *   DERIVED       + EXPLICIT   → EXCLUDE  (user declared disposable — respects intent)
     *   DERIVED       + UNKNOWN    → ASK      (no rule, no confirmation)
     *   REGENERATABLE + EXPLICIT   → REVIEW   (EXPLICIT doesn't override rebuild-cost
     *                                          argument — REVIEW is the whole reason
     *                                          REGENERATABLE exists separately from DERIVED)
     *   REGENERATABLE + UNKNOWN    → ASK      (no rule, no confirmation)
     *   UNRESOLVED    + EXPLICIT   → impossible — every path to EXPLICIT tier
     *                                          (§2.1 label/file, §3.1 correction) also
     *                                          sets a concrete data_nature
     */
    public function resolve(DataNature $dataNature, Tier $tier): Policy
    {
        if ($dataNature === DataNature::UNRESOLVED && $tier === Tier::EXPLICIT) {
            throw new \InvalidArgumentException(
                'UNRESOLVED×EXPLICIT cannot occur: every path to EXPLICIT tier '
                .'(docker label, .backup-policy file, UserClassificationCorrection) '
                .'also sets a concrete data_nature.'
            );
        }

        return match ([$dataNature, $tier]) {
            // PERSISTENT: always REQUIRED regardless of tier
            [DataNature::PERSISTENT, Tier::EXPLICIT] => Policy::REQUIRED,
            [DataNature::PERSISTENT, Tier::CONFIDENT] => Policy::REQUIRED,
            [DataNature::PERSISTENT, Tier::LIKELY] => Policy::REQUIRED,
            [DataNature::PERSISTENT, Tier::UNKNOWN] => Policy::REQUIRED,

            // DERIVED: cheap to rebuild — EXCLUDE when confident, ASK when uncertain
            [DataNature::DERIVED, Tier::EXPLICIT] => Policy::EXCLUDE,
            [DataNature::DERIVED, Tier::CONFIDENT] => Policy::EXCLUDE,
            [DataNature::DERIVED, Tier::LIKELY] => Policy::ASK,
            [DataNature::DERIVED, Tier::UNKNOWN] => Policy::ASK,

            // REGENERATABLE: expensive to rebuild — REVIEW when confident, ASK when uncertain
            // EXPLICIT doesn't override the rebuild-cost argument (§1 rationale)
            [DataNature::REGENERATABLE, Tier::EXPLICIT] => Policy::REVIEW,
            [DataNature::REGENERATABLE, Tier::CONFIDENT] => Policy::REVIEW,
            [DataNature::REGENERATABLE, Tier::LIKELY] => Policy::ASK,
            [DataNature::REGENERATABLE, Tier::UNKNOWN] => Policy::ASK,

            // UNRESOLVED: always ASK, except EXPLICIT which is impossible
            // (every path to EXPLICIT tier also sets a concrete data_nature —
            // the guard clause above catches this, but the arm exists for
            // match exhaustiveness; it's dead code)
            [DataNature::UNRESOLVED, Tier::EXPLICIT] => throw new \InvalidArgumentException(
                'UNRESOLVED×EXPLICIT cannot occur: every path to EXPLICIT tier '
                .'also sets a concrete data_nature.'
            ),
            [DataNature::UNRESOLVED, Tier::CONFIDENT] => Policy::ASK,
            [DataNature::UNRESOLVED, Tier::LIKELY] => Policy::ASK,
            [DataNature::UNRESOLVED, Tier::UNKNOWN] => Policy::ASK,

            // NOT_BACKABLE: never copyable (device nodes, sockets, single-file bind mounts)
            // — always EXCLUDE regardless of tier (backup-model.md §1)
            [DataNature::NOT_BACKABLE, Tier::EXPLICIT] => Policy::EXCLUDE,
            [DataNature::NOT_BACKABLE, Tier::CONFIDENT] => Policy::EXCLUDE,
            [DataNature::NOT_BACKABLE, Tier::LIKELY] => Policy::EXCLUDE,
            [DataNature::NOT_BACKABLE, Tier::UNKNOWN] => Policy::EXCLUDE,
        };
    }
}
