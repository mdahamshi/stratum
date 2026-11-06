<?php

namespace App\Services\StorageDiscovery;

use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\StorageItem;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merges a newly discovered application into an existing candidate application
 * when the operator confirms they are the same application.
 */
class ApplicationIdentityMerger
{
    /**
     * Confirm the proposal by merging the new application into the candidate.
     *
     * @param  ApplicationIdentityProposal  $proposal  The pending proposal to confirm
     * @param  int  $candidateId  The ID of the candidate application to merge into
     * @return Application The candidate application (updated with new facts)
     *
     * @throws InvalidArgumentException If the proposal is not pending, the candidate
     *                                  ID is not in the proposal's candidates, or the
     *                                  candidate belongs to a different server.
     */
    public function confirm(ApplicationIdentityProposal $proposal, int $candidateId): Application
    {
        // Validate the proposal is pending
        if ($proposal->status !== 'pending') {
            throw new InvalidArgumentException('Proposal is not pending.');
        }

        // Validate the candidate ID is in the proposal's candidate list
        $candidateIds = $proposal->candidate_application_ids;
        if (! in_array($candidateId, $candidateIds, true)) {
            throw new InvalidArgumentException('Candidate ID is not in the proposal\'s candidate list.');
        }

        // Load the candidate and validate it belongs to the same server
        $candidate = Application::findOrFail($candidateId);
        if ($candidate->server_id !== $proposal->server_id) {
            throw new InvalidArgumentException('Candidate belongs to a different server.');
        }

        // Load the new application (the one that was created during discovery)
        $newApplication = Application::findOrFail($proposal->application_id);
        if ($newApplication->server_id !== $proposal->server_id) {
            throw new InvalidArgumentException('New application belongs to a different server.');
        }

        return DB::transaction(function () use ($proposal, $candidate, $newApplication) {
            // Copy the new application's container facts to the candidate
            // preserving the candidate ID and never writing name_override
            $candidate->update([
                'container_name' => $newApplication->container_name,
                'slug' => $newApplication->slug,
                'name' => $newApplication->name,
                'image' => $newApplication->image,
                'metadata' => $newApplication->metadata,
                'runtime_env' => $newApplication->runtime_env,
                'compose_project' => $newApplication->compose_project,
                'compose_working_dir' => $newApplication->compose_working_dir,
                'compose_config_files' => $newApplication->compose_config_files,
                'compose_service' => $newApplication->compose_service,
                'compose_container_number' => $newApplication->compose_container_number,
                'identity_key' => $newApplication->identity_key,
            ]);

            // Repoint the new application's storage items to the candidate.
            // Collision-safe: storage_items has unique (server_id, application_id, mount_path).
            $discoveryFields = [
                'name',
                'host_path',
                'docker_volume_name',
                'mount_type',
                'backup_policy_declaration',
                'size_bytes',
                'size_unresolved_reason',
                'cache_dir_hits',
                'file_count',
                'recently_modified_file_count',
                'is_tmpfs',
                'is_not_backable',
                'is_stale',
                'stale_since',
                'mount_scope',
            ];

            $candidateItemsByPath = StorageItem::query()
                ->where('server_id', $proposal->server_id)
                ->where('application_id', $candidate->id)
                ->get()
                ->keyBy('mount_path');

            $newItems = StorageItem::query()
                ->where('server_id', $proposal->server_id)
                ->where('application_id', $newApplication->id)
                ->get();

            foreach ($newItems as $newItem) {
                $existing = $candidateItemsByPath->get($newItem->mount_path);

                if ($existing !== null) {
                    // Copy cast values (not raw attributes) so array casts such as
                    // cache_dir_hits are encoded exactly once on save.
                    $values = [];
                    foreach ($discoveryFields as $field) {
                        $values[$field] = $newItem->getAttribute($field);
                    }
                    $existing->fill($values);
                    $existing->save();
                    $newItem->delete();

                    continue;
                }

                $newItem->application_id = $candidate->id;
                $newItem->save();
            }

            // Clear the proposal's application_id before deleting the new application
            // to avoid foreign key constraint violation
            $proposal->application_id = null;
            $proposal->save();

            // Delete the new application
            $newApplication->delete();

            // Resolve the proposal
            $proposal->update([
                'status' => 'confirmed',
                'resolved_at' => now(),
            ]);

            return $candidate->fresh();
        });
    }

    /**
     * Reject the proposal, keeping both applications.
     *
     * @param  ApplicationIdentityProposal  $proposal  The pending proposal to reject
     *
     * @throws InvalidArgumentException If the proposal is not pending.
     */
    public function reject(ApplicationIdentityProposal $proposal): void
    {
        if ($proposal->status !== 'pending') {
            throw new InvalidArgumentException('Proposal is not pending.');
        }

        $proposal->update([
            'status' => 'rejected',
            'resolved_at' => now(),
        ]);
    }
}
