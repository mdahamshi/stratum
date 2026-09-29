<?php

namespace App\Exceptions;

use App\Models\BackupPlanItem;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Thrown when a backup plan cannot be finalized because it contains
 * items with policy = ASK or has a non-null blocked_reason (from unclassified
 * items or orphaned REQUIRED items).
 */
class PlanBlockedException extends RuntimeException
{
    /**
     * The collection of blocking items (policy = ASK). May be empty when the
     * plan is blocked due to a non-null blocked_reason from unclassified items
     * or orphaned REQUIRED items.
     *
     * @var Collection<int, BackupPlanItem>
     */
    protected Collection $blockingItems;

    /**
     * Create a new PlanBlockedException instance.
     *
     * @param  Collection<int, BackupPlanItem>  $blockingItems
     */
    public function __construct(Collection $blockingItems, string $message)
    {
        parent::__construct($message);
        $this->blockingItems = $blockingItems;
    }

    /**
     * Get the blocking items.
     *
     * @return Collection<int, BackupPlanItem>
     */
    public function blockingItems(): Collection
    {
        return $this->blockingItems;
    }

    /**
     * Get the count of blocking items.
     */
    public function count(): int
    {
        return $this->blockingItems->count();
    }
}
