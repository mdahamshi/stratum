<?php

namespace App\Services\DiskLayout;

use App\Enums\DataNature;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\StorageItem;
use App\Services\Classification\ClassificationResolution;
use App\Support\DiskLayoutDiskMapper;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Determines which StorageItems on a Proxmox guest need a Disk Layout
 * Advisory, per `classification-model.md` §4.
 *
 * The escalation condition for v1:
 *
 *   IF effective_data_nature IN (DERIVED, REGENERATABLE)
 *      AND host.is_proxmox_guest == true
 *      AND backing device shares a physical disk with the vzdump system disk
 *   THEN flag for Disk Layout Advisory
 *
 * "Effective" data_nature accounts for `UserClassificationCorrection`
 * overrides (the path may have been re-resolved to a different nature by
 * the user). This mirrors the classification page's `effectiveNatureFor`.
 *
 * The resolver is a pure function — given data, return a list of flagged
 * items. It does not write `DiskLayoutAdvisory` rows; the caller
 * orchestrates upserts.
 */
class EscalationResolver
{
    /**
     * @var array<string, DataNature>
     */
    private const ESCALABLE_NATURES = [
        DataNature::DERIVED->value => DataNature::DERIVED,
        DataNature::REGENERATABLE->value => DataNature::REGENERATABLE,
    ];

    /**
     * Evaluate every classified StorageItem on the server and return the subset
     * that meets the escalation condition.
     *
     * @param  EloquentCollection<int, StorageItem>  $storageItems  With 'application' and 'classifications' eager-loaded
     * @param  Collection<string, DataNature>  $correctedNatures  Keyed by path_signature
     * @return list<StorageItem> StorageItems whose effective nature is escalable and share a disk with the vzdump system disk
     */
    public static function evaluate(
        HostFact $hostFact,
        EloquentCollection $storageItems,
        Collection $correctedNatures,
    ): array {
        if (! $hostFact->is_proxmox_guest) {
            return [];
        }

        $diskLayout = $hostFact->disk_layout;

        if (empty($diskLayout)) {
            return [];
        }

        $systemDisk = DiskLayoutDiskMapper::systemDisk($diskLayout);

        if ($systemDisk === null) {
            return [];
        }

        $resolution = new ClassificationResolution($correctedNatures);
        $flagged = [];

        foreach ($storageItems as $item) {
            $effectiveNature = $resolution->effectiveNatureFor($item);

            if (! isset(self::ESCALABLE_NATURES[$effectiveNature->value])) {
                continue;
            }

            $hostPath = $item->host_path;

            if ($hostPath === null || $hostPath === '') {
                continue;
            }

            $backingDevice = DiskLayoutDiskMapper::backingDevice($diskLayout, $hostPath);

            if ($backingDevice !== null && DiskLayoutDiskMapper::samePhysicalDisk($backingDevice, $systemDisk)) {
                $flagged[] = $item;
            }
        }

        return $flagged;
    }
}
