<?php

namespace App\Services;

use App\Models\StorageItem;

/**
 * The write-side path_signature normalizer (classification-model.md §3.1/§5).
 *
 * `UserClassificationCorrection.path_signature` must be the SAME string the
 * engine's step-2 matcher (`UserClassificationCorrectionLookupMatcher`) reads
 * when a correction re-matches on the next classification run — otherwise a
 * correction written by the UNKNOWN-resolution UI would never apply. That
 * matcher's private `buildPathSignature()` is frozen and must not be edited
 * (AGENTS.md rule: app/Services/Classification/* is the core IP), so this is
 * the mirror rule that all WRITE paths use, pinned to it by contract tests
 * (see tests/Feature/ClassificationResultsPageTest and feature.md).
 *
 * Rule: `{application.slug}:{mount_path}` when an application is detected,
 * else the bare `mount_path` (classification-model.md §3.1 — app_slug +
 * normalized path, not a raw absolute path, so one correction applies across
 * hosts). Mirrors the matcher exactly, including its use of the LOADED
 * `application` relation rather than `application_id` — an unloaded relation
 * falls back to the bare path, matching the matcher's behavior byte-for-byte.
 */
class PathSignatureBuilder
{
    /**
     * Build the normalized path_signature for a StorageItem.
     */
    public static function forItem(StorageItem $item): string
    {
        // getRelation() is intentional: an unloaded relation must never
        // lazy-load a fresh query mid-render, and must fall back to the bare
        // path exactly like the engine's step-2 matcher does.
        $application = $item->relationLoaded('application')
            ? $item->getRelation('application')
            : null;

        if ($application !== null) {
            return $application->slug.':'.$item->mount_path;
        }

        return $item->mount_path;
    }
}
