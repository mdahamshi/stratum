<?php

namespace App\Services;

use App\Enums\Policy;
use App\Exceptions\PlanBlockedException;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Single-responsibility service for backup plan finalization gating.
 *
 * ASK (policy = ASK) items OR a non-null blocked_reason block finalization.
 * REQUIRED, REVIEW, and EXCLUDE items never block. A plan with ASK items
 * or a non-null blocked_reason is "review pending" (finalized_at = null,
 * blocked_reason populated). A plan with no ASK items and null blocked_reason
 * can be finalized (finalized_at = now(), blocked_reason = null).
 *
 * See backup-model.md §1 for the policy table and finalization rules.
 */
class PlanFinalization
{
    /**
     * Check if a plan can be finalized (has no ASK items and no blocked_reason).
     */
    public function canFinalize(BackupPlan $plan): bool
    {
        return $this->blockingItems($plan)->isEmpty() && $plan->blocked_reason === null;
    }

    /**
     * Get the items blocking finalization (policy = ASK), ordered by storage_item_id asc.
     *
     * @return Collection<int, BackupPlanItem>
     */
    public function blockingItems(BackupPlan $plan): Collection
    {
        return $plan->items()
            ->with('storageItem')
            ->where('policy', Policy::ASK)
            ->orderBy('storage_item_id')
            ->get();
    }

    /**
     * Finalize the plan, or throw if blocked by ASK items or blocked_reason.
     *
     * @throws PlanBlockedException When the plan has ASK items or a non-null blocked_reason.
     * @throws \LogicException When the plan is already finalized.
     */
    public function finalize(BackupPlan $plan): BackupPlan
    {
        if ($plan->finalized_at !== null) {
            throw new \LogicException('plan already finalized');
        }

        if ($plan->blocked_reason !== null) {
            throw new PlanBlockedException(collect(), $plan->blocked_reason);
        }

        $blockingItems = $this->blockingItems($plan);

        if ($blockingItems->isNotEmpty()) {
            $plan->blocked_reason = $this->formatBlockedReason($blockingItems);
            $plan->save();

            throw new PlanBlockedException($blockingItems, $plan->blocked_reason);
        }

        $plan->finalized_at = Carbon::now();
        $plan->blocked_reason = null;
        $plan->save();

        return $plan->fresh();
    }

    /**
     * Format the blocked_reason string deterministically.
     *
     * Format: "Blocked by N path(s): <mount>A, <mount>B" (capped at 5, then "… +N more")
     *
     * @param  Collection<int, BackupPlanItem>  $blockingItems
     */
    private function formatBlockedReason(Collection $blockingItems): string
    {
        $count = $blockingItems->count();
        $mounts = $blockingItems->take(5)->map(fn (BackupPlanItem $item) => $item->storageItem->mount_path)->all();
        $reason = 'Blocked by '.$count.' path(s): '.implode(', ', $mounts);

        if ($count > 5) {
            $reason .= ' … +'.($count - 5).' more';
        }

        return $reason;
    }
}
