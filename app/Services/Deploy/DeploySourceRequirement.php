<?php

namespace App\Services\Deploy;

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Services\Backup\DatabaseContainerDetector;
use Illuminate\Support\Collection;

/**
 * Determines which plan items require a deploy source path.
 *
 * A plan item requires a deploy source path when ALL of the following are true:
 * - Policy is SKIP or EXCLUDE
 * - Mount type is BIND or VOLUME (TMPFS excluded)
 * - The owning application's project has a staged compose entry in the backup manifest
 *   (backup-excluded applications excluded). Manifest capture status vocabulary:
 *   an entry counts as staged when its status is 'verified' or missing (missing
 *   status counts as staged); only entries with status 'failed' are excluded.
 * - The item is one the planner applies (database volumes skipped by
 *   includeDatabaseVolumes for labelled projects excluded)
 *
 * Auto-resolve union: items whose classification data_nature is REGENERATABLE
 * or DERIVED are auto-resolvable (the deploy creates an empty system directory
 * and the app rebuilds it) and do NOT require a user-provided deploy source.
 * PERSISTENT, UNRESOLVED, NOT_BACKABLE, and a null classification all require
 * a user source (a null classification is treated as persistent per the
 * task-895 convention; a dangling classification_id resolves to the same null
 * via the FK's nullOnDelete, so the two states are indistinguishable at load
 * time).
 */
final class DeploySourceRequirement
{
    /**
     * Get the plan items that require a deploy source path.
     *
     * @param  ?BackupPlan  $plan  The backup plan (must be finalized and unblocked)
     * @param  iterable<ManifestComposeFile>  $manifestComposeFiles  The compose files from the backup manifest
     * @return Collection<int, BackupPlanItem>
     */
    public function get(?BackupPlan $plan, iterable $manifestComposeFiles): Collection
    {
        // Guard: null plan or no compose files
        if ($plan === null || $manifestComposeFiles === []) {
            return collect();
        }

        // Get all plan items with SKIP or EXCLUDE policy that are not included
        $candidateItems = $plan->items()
            ->with(['storageItem.application', 'classification'])
            ->whereIn('policy', [Policy::SKIP, Policy::EXCLUDE])
            ->where('included', false)
            ->get();

        if ($candidateItems->isEmpty()) {
            return collect();
        }

        // Build a set of compose_project values that have a valid (non-failed) manifest entry.
        // Manifest capture status vocabulary: 'verified' (or missing, which counts as
        // staged) means the entry was captured; only 'failed' entries are excluded.
        $stagedProjects = collect($manifestComposeFiles)
            ->filter(fn ($entry) => (data_get($entry, 'status') ?? 'ok') !== 'failed')
            ->pluck('project')
            ->filter(fn ($p) => $p !== null && $p !== '' && $p !== 'unknown')
            ->unique()
            ->toArray();

        // Filter items that meet all criteria
        return $candidateItems->filter(function (BackupPlanItem $item) use ($stagedProjects): bool {
            $storageItem = $item->storageItem;
            if ($storageItem === null) {
                return false;
            }

            $application = $storageItem->application;
            if ($application === null) {
                return false;
            }

            // Guard: archived application
            if ($application->archived_at !== null) {
                return false;
            }

            // Guard: backup-excluded application
            if ($application->backup_excluded_at !== null) {
                return false;
            }

            // Mount type must be BIND or VOLUME (TMPFS excluded)
            if (! in_array($storageItem->mount_type, [MountType::BIND, MountType::VOLUME], true)) {
                return false;
            }

            // The application's compose_project must have a staged compose entry
            $composeProject = $application->compose_project;
            if ($composeProject === null || $composeProject === '' || $composeProject === 'unknown') {
                return false;
            }

            if (! in_array($composeProject, $stagedProjects, true)) {
                return false;
            }

            // For database volumes (VOLUME mount type on a database application),
            // they are only included by the planner when includeDatabaseVolumes=true,
            // which is only for unlabelled projects. For labelled projects, they are skipped.
            // So we need to check if this is a database volume on a labelled project.
            if ($storageItem->mount_type === MountType::VOLUME) {
                $engine = null;
                if ($application->image !== null && $application->image !== '') {
                    $engine = DatabaseContainerDetector::engineFor($application->image);
                }
                if ($engine !== null) {
                    // This is a database application's volume
                    // It requires a deploy source only if the project is unlabelled
                    // (i.e., the project is NOT in the manifest with a compose_project label)
                    // But we already checked that compose_project is in stagedProjects,
                    // which means it IS a labelled project. So database volumes on labelled
                    // projects do NOT require a deploy source.
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Whether a plan item requires a user-provided deploy source path.
     *
     * Auto-resolvable (no user source needed):
     * - data_nature REGENERATABLE or DERIVED — the deploy creates an empty
     *   system directory and the app rebuilds it
     * - storageItem is_stale = true — the mount no longer exists on the host,
     *   so demanding its location is meaningless. This stale check delegates to
     *   isStaleForDeploy, the single home shared with the migration wizard's
     *   filters (task-997).
     * All other natures (PERSISTENT, UNRESOLVED, NOT_BACKABLE) require a user
     * source. A null classification is treated as persistent (task-895
     * convention) and therefore requires a user source; a dangling
     * classification_id resolves to the same null via the FK's nullOnDelete, so
     * the two states are indistinguishable at load time.
     */
    public function requiresUserDeploySource(BackupPlanItem $item): bool
    {
        // Stale mounts no longer exist on the host; no user source is meaningful.
        // Delegated to isStaleForDeploy — the single home for the stale predicate
        // shared with the migration wizard's filters.
        if ($this->isStaleForDeploy($item)) {
            return false;
        }

        $classification = $item->classification;

        if ($classification === null) {
            return true;
        }

        return ! in_array($classification->data_nature, [DataNature::REGENERATABLE, DataNature::DERIVED], true);
    }

    /**
     * Single resolution for whether a plan item's underlying storage item is
     * stale (no longer present on the host). Used by the migration wizard's
     * excluded-items and deploy-source-items filters so the is_stale check has
     * one home.
     */
    public function isStaleForDeploy(BackupPlanItem $item): bool
    {
        $storageItem = $item->storageItem;

        return $storageItem !== null && $storageItem->is_stale;
    }
}
