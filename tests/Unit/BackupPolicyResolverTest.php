<?php

use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Services\BackupPolicyResolver;

beforeEach(function (): void {
    $this->resolver = new BackupPolicyResolver;
});

/**
 * Full matrix: every (data_nature, tier) combination → Policy.
 *
 * Documented rows (backup-model.md §1):
 *   PERSISTENT    + any tier   → REQUIRED
 *   DERIVED       + CONFIDENT  → EXCLUDE
 *   DERIVED       + LIKELY     → ASK
 *   REGENERATABLE + CONFIDENT  → REVIEW
 *   UNRESOLVED    + any tier   → ASK
 *   NOT_BACKABLE  + any tier   → EXCLUDE
 *
 * Inferred rows:
 *   DERIVED       + EXPLICIT   → EXCLUDE  (user declared disposable — respects intent)
 *   DERIVED       + UNKNOWN    → ASK      (no rule, no confirmation)
 *   REGENERATABLE + EXPLICIT   → REVIEW   (EXPLICIT doesn't override rebuild-cost argument)
 *   REGENERATABLE + LIKELY     → ASK      (heuristic only, can't surface rebuild cost)
 *   REGENERATABLE + UNKNOWN    → ASK      (no rule, no confirmation)
 *   UNRESOLVED    + EXPLICIT   → impossible — every path to EXPLICIT tier also
 *                                    sets a concrete data_nature (§2.1, §3.1)
 */

// --- PERSISTENT: always REQUIRED regardless of tier ---

it('returns REQUIRED for PERSISTENT + EXPLICIT', function (): void {
    expect($this->resolver->resolve(DataNature::PERSISTENT, Tier::EXPLICIT))
        ->toBe(Policy::REQUIRED);
});

it('returns REQUIRED for PERSISTENT + CONFIDENT', function (): void {
    expect($this->resolver->resolve(DataNature::PERSISTENT, Tier::CONFIDENT))
        ->toBe(Policy::REQUIRED);
});

it('returns REQUIRED for PERSISTENT + LIKELY', function (): void {
    expect($this->resolver->resolve(DataNature::PERSISTENT, Tier::LIKELY))
        ->toBe(Policy::REQUIRED);
});

it('returns REQUIRED for PERSISTENT + UNKNOWN', function (): void {
    expect($this->resolver->resolve(DataNature::PERSISTENT, Tier::UNKNOWN))
        ->toBe(Policy::REQUIRED);
});

// --- DERIVED ---

it('returns EXCLUDE for DERIVED + EXPLICIT', function (): void {
    expect($this->resolver->resolve(DataNature::DERIVED, Tier::EXPLICIT))
        ->toBe(Policy::EXCLUDE);
});

it('returns EXCLUDE for DERIVED + CONFIDENT', function (): void {
    expect($this->resolver->resolve(DataNature::DERIVED, Tier::CONFIDENT))
        ->toBe(Policy::EXCLUDE);
});

it('returns ASK for DERIVED + LIKELY', function (): void {
    expect($this->resolver->resolve(DataNature::DERIVED, Tier::LIKELY))
        ->toBe(Policy::ASK);
});

it('returns ASK for DERIVED + UNKNOWN', function (): void {
    expect($this->resolver->resolve(DataNature::DERIVED, Tier::UNKNOWN))
        ->toBe(Policy::ASK);
});

// --- REGENERATABLE ---

it('returns REVIEW for REGENERATABLE + EXPLICIT', function (): void {
    expect($this->resolver->resolve(DataNature::REGENERATABLE, Tier::EXPLICIT))
        ->toBe(Policy::REVIEW);
});

it('returns REVIEW for REGENERATABLE + CONFIDENT', function (): void {
    expect($this->resolver->resolve(DataNature::REGENERATABLE, Tier::CONFIDENT))
        ->toBe(Policy::REVIEW);
});

it('returns ASK for REGENERATABLE + LIKELY', function (): void {
    expect($this->resolver->resolve(DataNature::REGENERATABLE, Tier::LIKELY))
        ->toBe(Policy::ASK);
});

it('returns ASK for REGENERATABLE + UNKNOWN', function (): void {
    expect($this->resolver->resolve(DataNature::REGENERATABLE, Tier::UNKNOWN))
        ->toBe(Policy::ASK);
});

// --- UNRESOLVED: always ASK, except EXPLICIT which is impossible ---

it('throws for UNRESOLVED + EXPLICIT (impossible combination)', function (): void {
    $this->resolver->resolve(DataNature::UNRESOLVED, Tier::EXPLICIT);
})->throws(InvalidArgumentException::class, 'UNRESOLVED×EXPLICIT cannot occur');

it('returns ASK for UNRESOLVED + CONFIDENT', function (): void {
    expect($this->resolver->resolve(DataNature::UNRESOLVED, Tier::CONFIDENT))
        ->toBe(Policy::ASK);
});

it('returns ASK for UNRESOLVED + LIKELY', function (): void {
    expect($this->resolver->resolve(DataNature::UNRESOLVED, Tier::LIKELY))
        ->toBe(Policy::ASK);
});

it('returns ASK for UNRESOLVED + UNKNOWN', function (): void {
    expect($this->resolver->resolve(DataNature::UNRESOLVED, Tier::UNKNOWN))
        ->toBe(Policy::ASK);
});

// --- NOT_BACKABLE: always EXCLUDE ---

it('returns EXCLUDE for NOT_BACKABLE + EXPLICIT', function (): void {
    expect($this->resolver->resolve(DataNature::NOT_BACKABLE, Tier::EXPLICIT))
        ->toBe(Policy::EXCLUDE);
});

it('returns EXCLUDE for NOT_BACKABLE + CONFIDENT', function (): void {
    expect($this->resolver->resolve(DataNature::NOT_BACKABLE, Tier::CONFIDENT))
        ->toBe(Policy::EXCLUDE);
});

it('returns EXCLUDE for NOT_BACKABLE + LIKELY', function (): void {
    expect($this->resolver->resolve(DataNature::NOT_BACKABLE, Tier::LIKELY))
        ->toBe(Policy::EXCLUDE);
});

it('returns EXCLUDE for NOT_BACKABLE + UNKNOWN', function (): void {
    expect($this->resolver->resolve(DataNature::NOT_BACKABLE, Tier::UNKNOWN))
        ->toBe(Policy::EXCLUDE);
});
