<?php

namespace App\Services\Alerts;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use App\Models\StorageItem;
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
     *
     * Returns the drift count (0 when none).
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

        $nonOwned = $this->partitionOwnedContainers($containers);

        $remote = [];

        foreach ($nonOwned as $container) {
            foreach ($container['mounts'] ?? [] as $mount) {
                $type = strtolower((string) ($mount['type'] ?? ''));

                if ($type === 'bind') {
                    $source = (string) ($mount['source'] ?? '');
                    if ($source !== '') {
                        $remote[] = $source;
                    }
                } elseif ($type === 'volume') {
                    $name = (string) ($mount['name'] ?? '');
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

        if ($drift === []) {
            return 0;
        }

        $count = count($drift);

        $dedupKey = sprintf('new_mounts:%d', $server->getKey());

        $hours = (int) config('alerts.new_mounts.dedup_hours', 24);

        $isDeduped = Alert::query()
            ->where('server_id', $server->id)
            ->where('dedup_key', $dedupKey)
            ->where('created_at', '>=', now()->subHours($hours))
            ->exists();

        if (! $isDeduped) {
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

        return $count;
    }

    /**
     * @param  list<array<string, mixed>>  $containers
     * @return list<array<string, mixed>>
     */
    private function partitionOwnedContainers(array $containers): array
    {
        $isOwned = static function (array $container): bool {
            $labels = is_array($container['labels'] ?? null) ? $container['labels'] : [];
            $composeProject = $labels['com.docker.compose.project'] ?? null;
            $containerName = is_string($container['container_name'] ?? null) ? $container['container_name'] : '';

            return StratumOwnedContainer::isOwned($labels, $containerName, is_string($composeProject) ? $composeProject : null);
        };

        return array_values(array_filter($containers, static fn (array $container): bool => ! $isOwned($container)));
    }
}
