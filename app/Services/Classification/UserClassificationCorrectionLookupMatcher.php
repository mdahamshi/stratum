<?php

namespace App\Services\Classification;

use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use Illuminate\Support\Collection;

/**
 * Resolution step 2 of §3.1: EXPLICIT via this user's own correction.
 *
 * Looks up a UserClassificationCorrection matching the item's path_signature
 * (app slug + normalized mount_path), scoped to the current user (the
 * Server's owner, via Server.user_id). If found, the classification is
 * settled at EXPLICIT tier — the user already resolved this exact shape of
 * path once, so it isn't re-asked.
 *
 * This matcher is read-only: it never writes to or merges toward the curated
 * classification_rules.php table (classification-model.md §3.1).
 *
 * path_signature normalization: `slug:mount_path` when an application is
 * detected, bare `mount_path` otherwise. Normalizing by app_slug + relative
 * path (not raw absolute path) is what lets the same correction match across
 * different hosts for the same user — the entire point of the signature (§3.1).
 */
class UserClassificationCorrectionLookupMatcher
{
    /**
     * Attempt to resolve a StorageItem via a personal user correction.
     *
     * Only the owning user's own corrections are ever considered — a
     * different user's matching correction is excluded by the user_id
     * filter, never matched against. Returns a fully-formed (unsaved)
     * Classification when a matching correction exists, or null when no
     * correction fires — the engine should continue to the next step.
     *
     * @param  Collection<int, UserClassificationCorrection>  $userCorrections
     */
    public function resolve(StorageItem $item, Collection $userCorrections, ?int $userId): ?Classification
    {
        $pathSignature = $this->buildPathSignature($item);

        $correction = $userCorrections
            ->filter(fn (UserClassificationCorrection $c): bool => $c->user_id === $userId)
            ->first(fn (UserClassificationCorrection $c): bool => $c->path_signature === $pathSignature);

        if ($correction === null) {
            return null;
        }

        return new Classification([
            'data_nature' => $correction->data_nature,
            'tier' => Tier::EXPLICIT,
            'confidence' => 100,
            'reason' => 'EXPLICIT via personal correction: '
                .$correction->data_nature->value
                .', originally '.$correction->original_tier->value,
        ]);
    }

    /**
     * Build the normalized path_signature for a StorageItem.
     *
     * When an application is detected (slug from ContainerMountParser's
     * imageSlug()), the signature is `slug:mount_path` — this allows the
     * same correction to match across different hosts for the same user
     * (classification-model.md §3.1). When no app is detected, the bare
     * mount_path is used.
     */
    private function buildPathSignature(StorageItem $item): string
    {
        // A loaded Application (nullable application_id) provides the app slug.
        // getRelation() is intentional: unloaded relations must never lazy-load
        // a fresh query mid-classification in a DB-less unit test.
        $application = $item->relationLoaded('application')
            ? $item->getRelation('application')
            : null;

        if ($application !== null) {
            return $application->slug.':'.$item->mount_path;
        }

        return $item->mount_path;
    }
}
