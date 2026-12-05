<?php

namespace App\Services\Alerts;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ApplicationIdentityMatcher;
use App\Services\StorageDiscovery\ContainerMountParser;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;

class RemoteInventoryDriftCheck
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Compare a server's remote container inventory against its known mount
     * sources and create the NEW_MOUNTS coverage-gap alert when drift exists.
     * Also flags workload containers that match no known Application as NEW_APPS.
     *
     * Returns the mount-drift count (0 when none).
     */
    public function check(Server $server): int
    {
        $ps = $this->executor->execute($server, 'docker ps -q');

        if ($ps->failed() || trim($ps->stdout) === '') {
            return 0;
        }

        $ids = preg_split('/\s+/', trim($ps->stdout)) ?: [];

        $inspect = $this->executor->execute(
            $server,
            "docker inspect --format '{{json .}}' ".ShellQuote::paths($ids),
        );

        if ($inspect->failed()) {
            return 0;
        }

        $containers = ContainerMountParser::parse($inspect->stdout);

        $nonOwned = StratumOwnedContainer::partition($containers)['workloads'];

        $remote = [];

        foreach ($nonOwned as $container) {
            foreach ($container['mounts'] as $mount) {
                $type = strtolower($mount['type']);

                if ($type === 'bind') {
                    $source = $mount['source'];
                    if ($source !== '') {
                        $remote[] = $source;
                    }
                } elseif ($type === 'volume') {
                    $name = $mount['name'];
                    if ($name !== '') {
                        $remote[] = $name;
                    }
                }
            }
        }

        $remote = array_values(array_unique($remote));

        $known = [];

        foreach ($server->storageItems()->get() as $item) {
            /** @var StorageItem $item */
            if (is_string($item->host_path) && $item->host_path !== '') {
                $known[] = $item->host_path;
            }
            if (is_string($item->docker_volume_name) && $item->docker_volume_name !== '') {
                $known[] = $item->docker_volume_name;
            }
        }

        $known = array_values(array_unique($known));

        $drift = [];

        foreach ($remote as $source) {
            if (! in_array($source, $known, true)) {
                $drift[] = $source;
            }
        }

        $drift = array_values(array_unique($drift));
        sort($drift);

        $newApps = [];

        foreach ($nonOwned as $container) {
            $mountCount = count($container['mounts']);

            // Mount-bearing unknown containers are already surfaced by NEW_MOUNTS.
            // NEW_APPS targets mountless apps (e.g. PairDrop) that NEW_MOUNTS can never see.
            if ($mountCount > 0) {
                continue;
            }

            $match = ApplicationIdentityMatcher::match(
                $server,
                $container['labels'],
                $container['container_name'],
                $container['image'],
                $container['mounts'],
            );

            // Ambiguous candidates count as known (discovery resolves them).
            if ($match['application'] === null && $match['candidates']->isEmpty()) {
                $newApps[] = $container['container_name'];
            }
        }

        $newApps = array_values(array_unique($newApps));
        sort($newApps);

        if ($newApps !== []) {
            $appCount = count($newApps);
            $appDedupKey = sprintf('new_apps:%d', $server->getKey());
            $appHours = (int) config('alerts.new_apps.dedup_hours', 24);

            $appSilenced = app(AlertDedup::class)->silenced($server, $appDedupKey, $appHours);

            if (! $appSilenced) {
                Alert::create([
                    'server_id' => $server->id,
                    'alert_type' => AlertType::NEW_APPS,
                    'storage_item_id' => null,
                    'message' => sprintf('%d new app(s) detected — re-scan to classify.', $appCount),
                    'context' => [
                        'apps' => array_slice($newApps, 0, 5),
                        'total' => $appCount,
                    ],
                    'dedup_key' => $appDedupKey,
                ]);
            }
        }

        if ($drift === []) {
            return 0;
        }

        $count = count($drift);

        $dedupKey = sprintf('new_mounts:%d', $server->getKey());

        $hours = (int) config('alerts.new_mounts.dedup_hours', 24);

        // Shared guard: window dedup + per-key dismissal (coverage-gap family).
        // Volume growth / disk usage stay delete-only (no resolve event, 6h window).
        $isSilenced = app(AlertDedup::class)->silenced($server, $dedupKey, $hours);

        if (! $isSilenced) {
            Alert::create([
                'server_id' => $server->id,
                'alert_type' => AlertType::NEW_MOUNTS,
                'storage_item_id' => null,
                'message' => sprintf('%d new app mount(s) are not in the backup plan — re-scan to classify and re-plan.', $count),
                'context' => [
                    'mounts' => array_slice($drift, 0, 5),
                    'total' => $count,
                ],
                'dedup_key' => $dedupKey,
            ]);
        }

        // Return the mounts-drift count (not apps) so existing callers/tests
        // keep their int contract. New-app alerting is a side effect here.
        return $count;
    }
}
