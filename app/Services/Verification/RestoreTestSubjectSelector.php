<?php

namespace App\Services\Verification;

use App\Enums\DataNature;
use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use Illuminate\Support\Collection;

/**
 * Selects the subject application(s) for a verified restore test.
 *
 * Returns every application that owns at least one storage item with a
 * non-null docker_volume_name whose latest classification has
 * data_nature PERSISTENT, deduplicated by application, ordered by the
 * application's largest such item's size_bytes descending (unmeasured
 * items count as 0).
 *
 * When no application matches, falls back to a one-item collection of the
 * server's first application with a non-null image.
 */
class RestoreTestSubjectSelector
{
    /**
     * @return Collection<int, Application>
     */
    public function select(Server $server): Collection
    {
        $storageItems = StorageItem::where('server_id', $server->getKey())
            ->whereNotNull('docker_volume_name')
            ->whereHas('application')
            ->with(['application', 'classifications' => function ($query) {
                $query->latest('created_at');
            }])
            ->get();

        /** @var array<int, Application> $matched */
        $matched = [];
        /** @var array<int, int> $largestSize */
        $largestSize = [];

        foreach ($storageItems as $item) {
            $latestClassification = $item->classifications->first();

            if ($latestClassification === null) {
                continue;
            }

            if ($latestClassification->data_nature !== DataNature::PERSISTENT) {
                continue;
            }

            $application = $item->application;

            if ($application === null) {
                continue;
            }

            $applicationId = $application->getKey();
            $size = $item->size_bytes ?? 0;

            if (! array_key_exists($applicationId, $largestSize)) {
                $matched[$applicationId] = $application;
                $largestSize[$applicationId] = $size;
            } elseif ($size > $largestSize[$applicationId]) {
                $largestSize[$applicationId] = $size;
            }
        }

        if ($matched === []) {
            $fallback = $server->applications()->whereNotNull('image')->first();

            return $fallback !== null ? collect([$fallback]) : collect();
        }

        $entries = [];

        foreach ($matched as $applicationId => $application) {
            $entries[] = [
                'application' => $application,
                'size' => $largestSize[$applicationId],
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            return $b['size'] <=> $a['size'];
        });

        return collect(array_map(static fn (array $entry): Application => $entry['application'], $entries));
    }
}
