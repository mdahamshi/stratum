<?php

namespace App\Services;

use App\Enums\Policy;

/**
 * Snapshot of a backup plan item's policy state for diffing.
 *
 * Carries only the fields that participate in plan diffing (policy, included,
 * reason, excludes). Immutable value object — mirrors ConnectionCheckResult
 * conventions.
 *
 * @see backup-model.md §1.2
 */
final class PlanItemSnapshot
{
    /**
     * @param  array<int, array{path: string, reason: string|null}>|null  $excludes
     */
    public function __construct(
        public readonly Policy $policy,
        public readonly bool $included,
        public readonly ?string $reason,
        public readonly ?array $excludes = null,
    ) {}
}
