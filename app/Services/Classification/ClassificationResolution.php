<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;
use App\Services\PathSignatureBuilder;
use Illuminate\Support\Collection;

/**
 * Resolves the effective classification for a storage item, accounting for
 * user corrections. This consolidates the resolution logic that was previously
 * duplicated in EscalationResolver, the Classification Results page, and
 * BackupPlanBuilder.
 *
 * The service reads from both the Classification history and the user's
 * UserClassificationCorrection records but does not merge them — corrections
 * remain a separate model per classification-model.md §3.1.
 */
class ClassificationResolution
{
    /**
     * @param  Collection<string, DataNature>  $correctedNatures  Keyed by path_signature
     */
    public function __construct(
        protected Collection $correctedNatures,
    ) {}

    /**
     * Get the effective data nature for a storage item.
     *
     * If the user has a personal correction for this item's path_signature,
     * the correction's data_nature takes precedence over the latest classification.
     * Otherwise, the latest classification's data_nature is returned.
     * If no classification exists, returns UNRESOLVED.
     */
    public function effectiveNatureFor(StorageItem $item): DataNature
    {
        $signature = PathSignatureBuilder::forItem($item);

        if ($this->correctedNatures->has($signature)) {
            return $this->correctedNatures[$signature];
        }

        $latest = $this->latestFor($item);

        return $latest !== null ? $latest->data_nature : DataNature::UNRESOLVED;
    }

    /**
     * Get the effective tier for a storage item.
     *
     * When a user correction exists for the item's path_signature, the engine
     * promotes the tier to EXPLICIT (classification-model.md §3.1, step 2).
     * Otherwise, the latest classification's tier is returned.
     * If no classification exists, returns UNKNOWN.
     */
    public function effectiveTierFor(StorageItem $item): Tier
    {
        $signature = PathSignatureBuilder::forItem($item);

        if ($this->correctedNatures->has($signature)) {
            return Tier::EXPLICIT;
        }

        $latest = $this->latestFor($item);

        return $latest !== null ? $latest->tier : Tier::UNKNOWN;
    }

    /**
     * Get the latest classification for a storage item.
     *
     * Classification rows are append-only run history: every re-classify
     * appends a fresh row per item. This returns the most recent row by id.
     * Uses the loaded relation when available; falls back to a DB query.
     */
    public function latestFor(StorageItem $item): ?Classification
    {
        if ($item->relationLoaded('classifications')) {
            return $item->getRelation('classifications')->sortByDesc('id')->first();
        }

        return $item->classifications()->latest('id')->first();
    }
}
