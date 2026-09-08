<?php

namespace App\Services;

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * In-memory diff between a backup plan and its predecessor (joined on storage_item_id),
 * plus UNKNOWN-pile-over-time query across the previous_plan_id chain.
 *
 * No new tables, no persisted diff, no snapshot duplication — per backup-model.md §1.2.
 */
class PlanDiffService
{
    /**
     * Diff the current plan against its previous plan (or null for first plan).
     *
     * @return Collection<int, PlanItemChange> Sorted by storage_item_id asc (deterministic).
     */
    public function diff(BackupPlan $current, ?BackupPlan $previous = null): Collection
    {
        $currentItems = $this->loadItemsKeyed($current);
        $previousItems = $previous !== null ? $this->loadItemsKeyed($previous) : [];

        $allStorageItemIds = array_keys($currentItems + $previousItems);
        sort($allStorageItemIds);

        $changes = new Collection;

        foreach ($allStorageItemIds as $storageItemId) {
            $currentItem = $currentItems[$storageItemId] ?? null;
            $previousItem = $previousItems[$storageItemId] ?? null;

            if ($currentItem !== null && $previousItem === null) {
                $changes->push(new PlanItemChange(
                    change: 'added',
                    storageItemId: $storageItemId,
                    previous: null,
                    current: $this->toSnapshot($currentItem),
                ));

                continue;
            }

            if ($currentItem === null && $previousItem !== null) {
                $changes->push(new PlanItemChange(
                    change: 'removed',
                    storageItemId: $storageItemId,
                    previous: $this->toSnapshot($previousItem),
                    current: null,
                ));

                continue;
            }

            // Both are non-null here (previous branches handled null cases with continue)
            if ($this->hasChanged($currentItem, $previousItem)) {
                $changes->push(new PlanItemChange(
                    change: 'changed',
                    storageItemId: $storageItemId,
                    previous: $this->toSnapshot($previousItem),
                    current: $this->toSnapshot($currentItem),
                ));
            }
        }

        return $changes;
    }

    /**
     * Walk the previous_plan_id chain backward, returning per-plan UNKNOWN (ASK) counts and sizes.
     *
     * Returns newest → oldest (the input plan first, then its previous, etc.).
     * Only items with policy = ASK count. Null size_bytes treated as 0.
     * Hard cap of 100 linked plans with visited-set cycle guard.
     *
     * @return Collection<int, array{plan_id: int, generated_at: ?Carbon, unknown_item_count: int, unknown_size_bytes: int}>
     */
    public function unknownPileOverTime(BackupPlan $plan): Collection
    {
        $planIds = [];
        $visited = [];
        $current = $plan;

        while ($current !== null && count($planIds) < 100) {
            if (isset($visited[$current->id])) {
                break;
            }
            $visited[$current->id] = true;
            $planIds[] = $current->id;
            $current = $current->previousPlan;
        }

        $items = BackupPlanItem::query()
            ->whereIn('plan_id', $planIds)
            ->where('policy', Policy::ASK)
            ->select('plan_id', 'size_bytes')
            ->get();

        $grouped = $items->groupBy('plan_id')->map(function ($group) {
            return [
                'unknown_item_count' => $group->count(),
                'unknown_size_bytes' => $group->sum(fn ($item) => $item->size_bytes ?? 0),
            ];
        });

        $result = new Collection;

        foreach ($planIds as $planId) {
            $planModel = BackupPlan::find($planId);
            $data = $grouped[$planId] ?? ['unknown_item_count' => 0, 'unknown_size_bytes' => 0];

            $result->push([
                'plan_id' => $planId,
                'generated_at' => $planModel?->generated_at,
                'unknown_item_count' => $data['unknown_item_count'],
                'unknown_size_bytes' => $data['unknown_size_bytes'],
            ]);
        }

        return $result;
    }

    /**
     * @return array<int, BackupPlanItem>
     */
    private function loadItemsKeyed(BackupPlan $plan): array
    {
        return $plan->items()
            ->select('storage_item_id', 'policy', 'included', 'reason')
            ->get()
            ->keyBy('storage_item_id')
            ->all();
    }

    private function toSnapshot(BackupPlanItem $item): PlanItemSnapshot
    {
        return new PlanItemSnapshot(
            policy: $item->policy,
            included: $item->included,
            reason: $item->reason,
        );
    }

    private function hasChanged(BackupPlanItem $a, BackupPlanItem $b): bool
    {
        return $a->policy !== $b->policy
            || $a->included !== $b->included
            || $a->reason !== $b->reason;
    }
}
