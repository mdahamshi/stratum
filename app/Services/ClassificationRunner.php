<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\Server;
use App\Models\UserClassificationCorrection;

/**
 * Persistence path for ClassificationEngine::resolve() (build-order §2: manual
 * re-classification trigger).
 *
 * Runs the engine over a Server's current, non-stale StorageItems and appends
 * one fresh Classification row per item. The engine's step-2 matcher re-matches
 * the owner's existing corrections on `path_signature`, so an already-resolved
 * path settles at EXPLICIT on re-run — it is never re-asked.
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
     * Re-classify a server's current, non-stale storage items, appending one
     * Classification row per item. Stale items are skipped, never an error.
     * Returns the number of Classification rows persisted.
     */
    public function run(Server $server): int
    {
        $corrections = UserClassificationCorrection::query()
            ->where('user_id', $server->user_id)
            ->get();

        $persisted = 0;

        foreach ($server->storageItems()->with(['application', 'server'])->get() as $item) {
            if ($item->is_stale) {
                continue;
            }

            $classification = $this->engine->resolve($item, $corrections);
            $classification->storage_item_id = $item->id;
            $classification->save();

            $persisted++;
        }

        return $persisted;
    }
}
