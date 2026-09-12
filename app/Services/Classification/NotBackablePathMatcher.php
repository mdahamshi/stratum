<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;

/**
 * Resolution step 0 of §3.1: NOT_BACKABLE host fact.
 *
 * Reads the `is_not_backable` boolean cast populated by StorageDiscoveryService's
 * batched `stat -c %F` probe (batchFileTypes / populateFileType). A mount root that
 * is not a directory (socket, fifo, char device, block device, or single-file bind
 * mount such as /var/run/docker.sock or /etc/localtime) can never be backed up —
 * restic/vzdump/PBS cannot copy these file types.
 *
 * This is a hard host fact gathered during discovery (classification-model.md §0.1:
 * NOT_BACKABLE is a host fact, not a curated rule or heuristic). Per AGENTS rule 2,
 * this matcher parses the persisted host fact on the Laravel side; it never shells
 * out, SSHes, or re-derives it.
 *
 * Precedence: this runs FIRST in ClassificationEngine::resolve(), immediately after
 * the stale-item guard and BEFORE ExplicitMetadataMatcher (step 1). A device node /
 * socket / single-file bind-mount root can never be copied, so it must win over an
 * app-declared docker label or .backup-policy declaration, not be overridden by one.
 * It resolves at EXPLICIT tier (same tier as step 1) — not a new tier, but a
 * higher-precedence EXPLICIT host fact checked before the metadata sources.
 */
class NotBackablePathMatcher
{
    /**
     * Attempt to resolve a StorageItem via the NOT_BACKABLE host fact.
     *
     * Returns a fully-formed (unsaved) Classification when the host fact is
     * confirmed, or null when is_not_backable is false — the engine should
     * continue to the next resolution step.
     */
    public function resolve(StorageItem $item): ?Classification
    {
        if (! $item->is_not_backable) {
            return null;
        }

        return new Classification([
            'data_nature' => DataNature::NOT_BACKABLE,
            'tier' => Tier::EXPLICIT,
            'confidence' => 100,
            'reason' => 'EXPLICIT via host fact: mount root is not a directory (device/socket/pipe/single-file bind mount)',
        ]);
    }
}
