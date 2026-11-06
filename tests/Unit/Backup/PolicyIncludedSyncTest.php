<?php

namespace Tests\Unit\Backup;

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Services\Backup\BackupExclusionResolver;
use App\Services\BackupPlanBuilder;
use App\Services\BackupPolicyResolver;
use App\Services\SharedMountPolicyResolver;

/**
 * Contract test pinning the seam between BackupPolicyResolver and
 * BackupPlanBuilder (phase-14b audit, duplicated-logic #2).
 *
 * The policy for a path is a pure function of (data_nature, tier) resolved by
 * BackupPolicyResolver; BackupPlanBuilder then turns that Policy into the
 * `included` boolean via includedFromPolicy(). The two halves must stay in
 * sync with the frozen matrix in backup-model.md §1:
 *
 *                  EXPLICIT  CONFIDENT  LIKELY  UNKNOWN
 *   PERSISTENT     REQUIRED  REQUIRED   REQUIRED REQUIRED   → included
 *   DERIVED        EXCLUDE   EXCLUDE    ASK      ASK        → EXCLUDE excluded, ASK excluded
 *   NOT_BACKABLE   EXCLUDE   EXCLUDE    EXCLUDE  EXCLUDE    → excluded
 *   REGENERATABLE  REVIEW    REVIEW     ASK      ASK        → REVIEW included, ASK excluded
 *   UNRESOLVED     — *       ASK        ASK      ASK        → excluded
 *
 * Included mapping (backup-model.md §1): REQUIRED|REVIEW → included;
 * EXCLUDE|ASK → excluded. REGENERATABLE defaults to included (REVIEW) — the
 * whole reason it is split out from DERIVED.
 *
 * This is a GUARD test: it pins existing behavior. A red case means production
 * drifted from the spec and must be reported, not "fixed" here.
 */
beforeEach(function (): void {
    $this->resolver = new BackupPolicyResolver;

    // includedFromPolicy() is protected on BackupPlanBuilder. Expose the REAL
    // parent implementation through an anonymous subclass that delegates to it —
    // the same seam shape already used in BackupPlanBuilderTest — rather than
    // re-implementing the mapping in the test (which would not pin anything) or
    // widening production visibility. No production code changes were made.
    $this->builder = new class(new BackupPolicyResolver, new SharedMountPolicyResolver, new BackupExclusionResolver) extends BackupPlanBuilder
    {
        public function __construct(BackupPolicyResolver $resolver, SharedMountPolicyResolver $sharedMounts, BackupExclusionResolver $exclusionResolver)
        {
            parent::__construct($resolver, $sharedMounts, $exclusionResolver);
        }

        public function includedFromPolicy(Policy $policy): bool
        {
            return parent::includedFromPolicy($policy);
        }
    };
});

it('pins the (data_nature, tier) -> policy -> included contract for every combination', function (DataNature $nature, Tier $tier, ?Policy $policy, bool $included): void {
    // UNRESOLVED × EXPLICIT is the single impossible combination (matrix "— *"):
    // every path to EXPLICIT also sets a concrete data_nature, so the resolver
    // throws. It is enumerated for full coverage, but has no policy/included row.
    if ($policy === null) {
        expect(fn () => $this->resolver->resolve($nature, $tier))
            ->toThrow(\InvalidArgumentException::class, 'UNRESOLVED×EXPLICIT cannot occur');

        return;
    }

    $resolved = $this->resolver->resolve($nature, $tier);

    expect($resolved)->toBe($policy)
        ->and($this->builder->includedFromPolicy($resolved))->toBe($included);
})->with([
    // PERSISTENT — always REQUIRED regardless of tier → included
    [DataNature::PERSISTENT, Tier::EXPLICIT, Policy::REQUIRED, true],
    [DataNature::PERSISTENT, Tier::CONFIDENT, Policy::REQUIRED, true],
    [DataNature::PERSISTENT, Tier::LIKELY, Policy::REQUIRED, true],
    [DataNature::PERSISTENT, Tier::UNKNOWN, Policy::REQUIRED, true],

    // DERIVED — EXCLUDE when certain, ASK when uncertain → excluded
    [DataNature::DERIVED, Tier::EXPLICIT, Policy::EXCLUDE, false],
    [DataNature::DERIVED, Tier::CONFIDENT, Policy::EXCLUDE, false],
    [DataNature::DERIVED, Tier::LIKELY, Policy::ASK, false],
    [DataNature::DERIVED, Tier::UNKNOWN, Policy::ASK, false],

    // REGENERATABLE — expensive to rebuild, so REVIEW when certain → included;
    // ASK when uncertain → excluded. EXPLICIT does not override the rebuild-cost
    // argument (§1 rationale).
    [DataNature::REGENERATABLE, Tier::EXPLICIT, Policy::REVIEW, true],
    [DataNature::REGENERATABLE, Tier::CONFIDENT, Policy::REVIEW, true],
    [DataNature::REGENERATABLE, Tier::LIKELY, Policy::ASK, false],
    [DataNature::REGENERATABLE, Tier::UNKNOWN, Policy::ASK, false],

    // UNRESOLVED — always ASK → excluded; EXPLICIT is impossible (throws)
    [DataNature::UNRESOLVED, Tier::EXPLICIT, null, false],
    [DataNature::UNRESOLVED, Tier::CONFIDENT, Policy::ASK, false],
    [DataNature::UNRESOLVED, Tier::LIKELY, Policy::ASK, false],
    [DataNature::UNRESOLVED, Tier::UNKNOWN, Policy::ASK, false],

    // NOT_BACKABLE — never copyable (device nodes, sockets, single-file bind
    // mounts) → always EXCLUDE regardless of tier → excluded
    [DataNature::NOT_BACKABLE, Tier::EXPLICIT, Policy::EXCLUDE, false],
    [DataNature::NOT_BACKABLE, Tier::CONFIDENT, Policy::EXCLUDE, false],
    [DataNature::NOT_BACKABLE, Tier::LIKELY, Policy::EXCLUDE, false],
    [DataNature::NOT_BACKABLE, Tier::UNKNOWN, Policy::EXCLUDE, false],
]);
