<?php

namespace App\Services\Verification;

use App\Enums\MountType;
use App\Models\Application;
use App\Models\StorageItem;
use Illuminate\Support\Collection;

final class VolumeRestoredRule
{
    /**
     * @param  Collection<int, StorageItem>  $storageItems
     * @param  list<string>  $snapshotPaths
     */
    public static function isRestored(Application $application, Collection $storageItems, array $snapshotPaths): bool
    {
        foreach ($storageItems as $item) {
            if ($item->application_id !== $application->getKey()) {
                continue;
            }

            if ($item->mount_type !== MountType::VOLUME) {
                continue;
            }

            if ($item->docker_volume_name === null) {
                continue;
            }

            $volumePath = '/var/lib/docker/volumes/'.$item->docker_volume_name.'/_data';

            if (in_array($volumePath, $snapshotPaths, true)) {
                return true;
            }
        }

        return false;
    }
}
