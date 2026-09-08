<?php

namespace App\Services;

/**
 * Represents a single change between two backup plans for one storage item.
 *
 * The $change field is one of: 'added', 'removed', 'changed'.
 * For 'added': $previous is null, $current is populated.
 * For 'removed': $previous is populated, $current is null.
 * For 'changed': both $previous and $current are populated (at least one field differs).
 *
 * @see backup-model.md §1.2
 */
final class PlanItemChange
{
    /**
     * @param  'added'|'removed'|'changed'  $change
     */
    public function __construct(
        public readonly string $change,
        public readonly int $storageItemId,
        public readonly ?PlanItemSnapshot $previous,
        public readonly ?PlanItemSnapshot $current,
    ) {}
}
