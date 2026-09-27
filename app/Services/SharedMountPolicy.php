<?php

namespace App\Services;

use App\Enums\Policy;

/**
 * The outcome of the shared-mount early step for one StorageItem: the policy
 * the planner must use instead of the (data_nature, tier) matrix result, and
 * the reason fragment that explains it on the plan item.
 *
 * Carries no data_nature and no tier on purpose: `mount_scope` is a
 * where-the-data-lives host fact (architecture rule 4 — the two dimensions are
 * never merged), so the gate can only hand back a Policy + reason.
 *
 * @see backup-model.md §1 — the shared-mount early step
 */
final class SharedMountPolicy
{
    public function __construct(
        public readonly Policy $policy,
        public readonly string $reason,
    ) {}
}
