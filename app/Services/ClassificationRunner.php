<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\Server;
use App\Models\UserClassificationCorrection;

/**
 * Persistence path for ClassificationEngine::resolve() (build-order §2: manual
 * re-classification trigger).
 *
 * Runs the engine over a Server's current StorageItems and appends one fresh
 * Classification row per item. Stale items are skipped (never an error) EXCEPT
 * those whose path signature has a user correction — the correction folds in via
 * the engine's step-2 matcher, which fires before any signal matchers, so the
 * appended row derives from the correction, not from stale signals. The step-2
 * matcher re-matches the owner's existing corrections on `path_signature`, so an
 * already-resolved path settles at EXPLICIT on re-run — it is never re-asked.
 *
 * A run is purely the appended Classification rows: no UserClassificationCorrection
 * writes, no StorageItem mutation, and no ClassificationRun/ClassificationBatch
 * model. Appended rows are append-only run history — never updated or pruned.
 */
class ClassificationRunner
{
    public function __construct(
        protected ClassificationEngine $engine,
    ) {}

    /**
     * Re-classify a server's current storage items, appending one Classification
     * row per item. Stale items are skipped (never an error) except those whose
     * path signature has a user correction — for those, the correction folds in
     * (the engine's step-2 matcher applies it before signal matchers). Returns
     * the number of Classification rows persisted.
     */
    public function run(Server $server): int
    {
        $corrections = UserClassificationCorrection::query()
            ->where('user_id', $server->user_id)
            ->get();
        $correctedSignatures = $corrections->pluck('path_signature')->flip();

        $persisted = 0;

        foreach ($server->storageItems()->with(['application', 'server'])->get() as $item) {
            $hasCorrection = $correctedSignatures->has(PathSignatureBuilder::forItem($item));

            if ($item->is_stale && ! $hasCorrection) {
                continue;
            }

            // A corrected stale item is allowed through so the engine's step-2
            // correction matcher can fold the correction in. The engine rejects
            // stale items by default; mask staleness in-memory only (never saved)
            // for this correction-fold-in case (the only stale items that reach
            // this point are those with a correction).
            $originalIsStale = $item->is_stale;
            if ($originalIsStale) {
                $item->is_stale = false;
            }

            $classification = $this->engine->resolve($item, $corrections);
            $item->is_stale = $originalIsStale;

            $classification->storage_item_id = $item->id;
            $classification->save();

            $persisted++;
        }

        return $persisted;
    }
}
