<?php

namespace App\Services\Verification;

use App\Enums\DataNature;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlanItem;
use App\Models\StorageItem;
use Illuminate\Support\Collection;

/**
 * Finds PERSISTENT storage items that this backup deliberately excluded.
 *
 * A subject whose PERSISTENT data is not in the snapshot cannot prove a
 * meaningful restore, so the runner records it as unverifiable instead of
 * failing the run. An excluded database volume covered by an `ok` dump is not
 * unverifiable: the dump is a real fallback (verification-model.md §1).
 */
final class UnverifiableSubjectDetector
{
    private const REMEDY = 'Provide it as an excluded-mount source when deploying the restored stack.';

    /**
     * @param  Collection<int, Application>  $applications
     * @param  list<string>  $snapshotPaths
     * @return list<array{path: string, reason: string}>
     */
    public function detect(Backup $backup, Collection $applications, array $snapshotPaths): array
    {
        $applicationIds = $applications->pluck('id')->filter()->values();

        if ($applicationIds->isEmpty()) {
            return [];
        }

        $items = StorageItem::query()
            ->whereIn('application_id', $applicationIds)
            ->with(['classifications' => fn ($query) => $query->latest('created_at')->latest('id')])
            ->get();

        /** @var Collection<int, Application> $applicationsById */
        $applicationsById = $applications->keyBy(fn (Application $application): int => $application->getKey());
        $okDumpContainerNames = $this->okDumpContainerNames($backup);
        $excludedPlanItems = $this->excludedPlanItemsByStorageItem($backup);

        $excluded = [];

        foreach ($items as $item) {
            $classification = $item->classifications->sortByDesc('id')->first();

            if ($classification === null || $classification->data_nature !== DataNature::PERSISTENT) {
                continue;
            }

            // Only a plan-excluded item counts: an item the plan never recorded
            // is not "excluded from this backup", it simply was not planned.
            $planItem = $excludedPlanItems->get($item->getKey());

            if ($planItem === null) {
                continue;
            }

            $containerName = $applicationsById->get($item->application_id)?->container_name;

            if (is_string($containerName) && in_array($containerName, $okDumpContainerNames, true)) {
                continue;
            }

            $path = $this->excludedPath($item, $snapshotPaths);

            if ($path === null) {
                continue;
            }

            $planReason = $planItem->reason;

            $reason = "PERSISTENT path {$path} is excluded from this backup";

            if ($planReason !== null && $planReason !== '') {
                $reason .= ' ('.$planReason.')';
            }

            $excluded[] = [
                'path' => $path,
                'reason' => $reason.' '.self::REMEDY,
            ];
        }

        return $excluded;
    }

    /**
     * The item's path when it is absent from the snapshot, or null when restored.
     *
     * "Restored" mirrors the runner's present-item predicate: either the item's
     * host path (or named-volume data path) is in the snapshot, or its container
     * mount path matches a snapshot root. The mount-path fallback keeps the
     * detector consistent with how the runner decides which items it can mount.
     *
     * @param  list<string>  $snapshotPaths
     */
    private function excludedPath(StorageItem $item, array $snapshotPaths): ?string
    {
        $mountPath = $item->mount_path;

        if ($item->docker_volume_name !== null && $item->docker_volume_name !== '') {
            $volumePath = '/var/lib/docker/volumes/'.$item->docker_volume_name.'/_data';

            if ($this->pathPresent($volumePath, $mountPath, $snapshotPaths)) {
                return null;
            }

            return $item->host_path ?? $volumePath;
        }

        if ($item->host_path === null || $item->host_path === '') {
            return null;
        }

        return $this->pathPresent($item->host_path, $mountPath, $snapshotPaths)
            ? null
            : $item->host_path;
    }

    /**
     * @param  list<string>  $snapshotPaths
     */
    private function pathPresent(string $path, ?string $mountPath, array $snapshotPaths): bool
    {
        if ($mountPath !== null && $mountPath !== '' && in_array($mountPath, $snapshotPaths, true)) {
            return true;
        }

        return $this->pathUnderAnyRoot($path, $snapshotPaths);
    }

    /**
     * @param  list<string>  $snapshotPaths
     */
    private function pathUnderAnyRoot(string $path, array $snapshotPaths): bool
    {
        $normalizedPath = rtrim($path, '/');

        foreach ($snapshotPaths as $root) {
            if ($root === '') {
                continue;
            }

            $normalizedRoot = rtrim($root, '/');

            if ($normalizedPath === $normalizedRoot) {
                return true;
            }

            if ($normalizedRoot !== '' && str_starts_with($normalizedPath, $normalizedRoot.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function okDumpContainerNames(Backup $backup): array
    {
        $dumps = $backup->manifest['db_dumps'] ?? [];

        if (! is_array($dumps)) {
            return [];
        }

        $names = [];

        foreach ($dumps as $dump) {
            if (! is_array($dump) || ($dump['status'] ?? null) !== 'ok') {
                continue;
            }

            $name = $dump['container_name'] ?? null;

            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Plan items this backup excluded, keyed by storage item id.
     *
     * @return Collection<int, BackupPlanItem>
     */
    private function excludedPlanItemsByStorageItem(Backup $backup): Collection
    {
        $plan = $backup->plan;

        if ($plan === null) {
            return collect();
        }

        return $plan->items()
            ->where('included', false)
            ->get()
            ->keyBy('storage_item_id');
    }
}
