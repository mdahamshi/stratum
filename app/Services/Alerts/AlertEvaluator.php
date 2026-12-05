<?php

namespace App\Services\Alerts;

use App\Enums\AlertType;
use App\Enums\DataNature;
use App\Models\Alert;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Backup\BackupExclusionResolver;
use App\Services\Measurements\StorageMeasurementStore;
use App\Support\LocalTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class AlertEvaluator
{
    public function __construct(
        protected StorageMeasurementStore $measurements
    ) {}

    /**
     * Evaluate all alert rules for a server.
     *
     * Returns created alerts (empty if none triggered or all deduped).
     *
     * @return Collection<int, Alert>
     */
    public function evaluate(Server $server): Collection
    {
        $alerts = collect();

        $alerts = $alerts->merge($this->evaluateVolumeGrowth($server));
        $alerts = $alerts->merge($this->evaluateDiskUsage($server));
        $alerts = $alerts->merge($this->evaluateRequiredMountGone($server));

        return $alerts;
    }

    /**
     * Evaluate volume growth alerts for all storage items on the server.
     *
     * @return Collection<int, Alert>
     */
    public function evaluateVolumeGrowth(Server $server): Collection
    {
        $config = config('alerts.volume_growth');
        $windowHours = $config['window_hours'];
        $minGrowthBytes = $config['min_growth_bytes'];
        $dedupHours = $config['dedup_hours'];

        $items = $server->storageItems()
            ->where('is_stale', false)
            ->where('is_not_backable', false)
            ->whereNotNull('size_bytes')
            ->get();

        $alerts = collect();

        foreach ($items as $item) {
            $growth = $this->measurements->itemGrowthOver($item, $windowHours);

            if ($growth === null || $growth <= 0) {
                continue;
            }

            $classification = $item->classifications()->latest('created_at')->first();
            $dataNature = $classification !== null ? $classification->data_nature : DataNature::UNRESOLVED;
            $threshold = $minGrowthBytes + ($config['per_data_nature'][$dataNature->value] ?? $config['per_data_nature']['UNRESOLVED']);

            if ($growth < $threshold) {
                continue;
            }

            $dedupKey = $this->volumeGrowthDedupKey($item);

            if ($this->isDeduped($server, $dedupKey, $dedupHours)) {
                continue;
            }

            $message = $this->formatVolumeGrowthMessage($item, $growth, $windowHours);

            $alert = Alert::create([
                'server_id' => $server->id,
                'alert_type' => AlertType::VOLUME_GROWTH,
                'storage_item_id' => $item->id,
                'message' => $message,
                'context' => [
                    'growth_bytes' => $growth,
                    'window_hours' => $windowHours,
                    'used_pct' => null,
                    'mount' => $item->host_path ?? $item->mount_path,
                    'contributions' => [],
                    'data_nature' => $dataNature->value,
                    'threshold_bytes' => $threshold,
                ],
                'dedup_key' => $dedupKey,
            ]);

            $alerts->push($alert);
        }

        return $alerts;
    }

    /**
     * Evaluate disk usage alerts for all mount targets on the server.
     *
     * @return Collection<int, Alert>
     */
    public function evaluateDiskUsage(Server $server): Collection
    {
        $config = config('alerts.disk_usage');
        $thresholdPct = $config['used_pct_threshold'];
        $windowHours = $config['window_hours'];
        $dedupHours = $config['dedup_hours'];
        $maxContributors = $config['max_contributors'];

        $mountTargets = $server->diskUsageSnapshots()
            ->select('mount_target')
            ->distinct()
            ->pluck('mount_target');

        $alerts = collect();

        foreach ($mountTargets as $mountTarget) {
            $usage = $this->measurements->latestDiskUsage($server, $mountTarget);

            if ($usage === null) {
                continue;
            }

            if ($usage['used_pct'] < $thresholdPct) {
                continue;
            }

            $dedupKey = $this->diskUsageDedupKey($mountTarget);

            if ($this->isDeduped($server, $dedupKey, $dedupHours)) {
                continue;
            }

            $contributions = $this->measurements->itemGrowthByMount($server, $mountTarget, $windowHours)
                ->take($maxContributors)
                ->map(function (array $item): array {
                    return [
                        'label' => $item['item']->name,
                        'growth_bytes' => $item['growth_bytes'],
                    ];
                })
                ->values()
                ->toArray();

            $message = $this->formatDiskUsageMessage($mountTarget, $usage['used_pct'], $contributions);

            $alert = Alert::create([
                'server_id' => $server->id,
                'alert_type' => AlertType::DISK_USAGE,
                'storage_item_id' => null,
                'message' => $message,
                'context' => [
                    'growth_bytes' => null,
                    'window_hours' => $windowHours,
                    'used_pct' => round($usage['used_pct'], 1),
                    'mount' => $mountTarget,
                    'contributions' => $contributions,
                    'threshold_pct' => $thresholdPct,
                ],
                'dedup_key' => $dedupKey,
            ]);

            $alerts->push($alert);
        }

        return $alerts;
    }

    /**
     * Check if an alert with the given dedup_key was created within the dedup
     * window, or the key has been dismissed by the user.
     *
     * Delegates to AlertDedup so the window semantics and dismissal guard stay
     * in one place (three pre-existing inline copies + dismissal = rule of three).
     */
    protected function isDeduped(Server $server, string $dedupKey, int $dedupHours): bool
    {
        return app(AlertDedup::class)->silenced($server, $dedupKey, $dedupHours);
    }

    /**
     * Generate dedup key for volume growth alerts.
     * Format: volume_growth:{storage_item_id}
     */
    protected function volumeGrowthDedupKey(StorageItem $item): string
    {
        return "volume_growth:{$item->id}";
    }

    /**
     * Generate dedup key for disk usage alerts.
     * Format: disk_usage:{mount_target} (normalized)
     */
    protected function diskUsageDedupKey(string $mountTarget): string
    {
        $normalized = Str::slug(trim($mountTarget, '/'), '_');

        return "disk_usage:{$normalized}";
    }

    /**
     * Evaluate required mount gone alerts for all stale storage items on the server.
     *
     * Alerts when a storage item has stale_since set AND its latest classification's
     * data_nature is PERSISTENT or REGENERATABLE — the natures that default to backed up
     * (REQUIRED/REVIEW policies). DERIVED / NOT_BACKABLE / UNRESOLVED never alert.
     *
     * Items on an archived application never alert: archived means user-dismissed and out of
     * alert scope, and because a re-deployed container matches no archived application it
     * re-enters coverage as a fresh application — dismissal is per-app-lifetime, never a
     * permanent exclusion.
     *
     * @return Collection<int, Alert>
     */
    public function evaluateRequiredMountGone(Server $server): Collection
    {
        $config = config('alerts.required_mount_gone');
        $dedupHours = $config['dedup_hours'];

        $exclusionSet = app(BackupExclusionResolver::class)->forServer($server);

        $items = $server->storageItems()
            ->with('application')
            ->where('is_stale', true)
            ->whereNotNull('stale_since')
            ->where('is_not_backable', false)
            ->get();

        $alerts = collect();

        foreach ($items as $item) {
            if ($item->application !== null && $exclusionSet->excludes($item->application)) {
                continue;
            }

            if ($item->application !== null && $item->application->archived_at !== null) {
                continue;
            }

            $classification = $item->classifications()->latest('created_at')->first();
            $dataNature = $classification !== null ? $classification->data_nature : DataNature::UNRESOLVED;

            // Only alert for PERSISTENT or REGENERATABLE — the natures that default to backed up
            if (! in_array($dataNature, [DataNature::PERSISTENT, DataNature::REGENERATABLE], true)) {
                continue;
            }

            $dedupKey = $this->requiredMountGoneDedupKey($item);

            if ($this->isDeduped($server, $dedupKey, $dedupHours)) {
                continue;
            }

            $message = $this->formatRequiredMountGoneMessage($item, $server);

            $alert = Alert::create([
                'server_id' => $server->id,
                'alert_type' => AlertType::REQUIRED_MOUNT_GONE,
                'storage_item_id' => $item->id,
                'message' => $message,
                'context' => [
                    'growth_bytes' => null,
                    'window_hours' => null,
                    'used_pct' => null,
                    'mount' => $item->host_path ?? $item->mount_path,
                    'contributions' => [],
                    'data_nature' => $dataNature->value,
                    'stale_since' => $item->stale_since?->toIso8601String(),
                ],
                'dedup_key' => $dedupKey,
            ]);

            $alerts->push($alert);
        }

        return $alerts;
    }

    /**
     * Generate dedup key for required mount gone alerts.
     * Format: required_mount_gone:{storage_item_id}
     */
    protected function requiredMountGoneDedupKey(StorageItem $item): string
    {
        return "required_mount_gone:{$item->id}";
    }

    /**
     * Format required mount gone message.
     * "PostgreSQL data at /var/lib/postgresql/data on server-1 has been stale since 2025-01-15 — backup coverage gap"
     */
    protected function formatRequiredMountGoneMessage(StorageItem $item, Server $server): string
    {
        $mount = $item->host_path ?? $item->mount_path;
        $staleSince = LocalTime::format($item->stale_since, 'Y-m-d', $server->user) ?? 'unknown';

        return "{$item->name} at {$mount} on {$server->name} has been stale since {$staleSince} — backup coverage gap";
    }

    /**
     * Format volume growth message matching the roadmap mockup:
     * "Jellyfin cache grew 35 GB in 24 hours ⚠"
     */
    protected function formatVolumeGrowthMessage(StorageItem $item, int $growthBytes, int $windowHours): string
    {
        $label = $item->name;
        $growthGib = $this->formatBytes($growthBytes);

        return "{$label} grew {$growthGib} in {$windowHours} hours \u{26a0}";
    }

    /**
     * Format disk usage message matching the roadmap mockup:
     * "Disk at 85% — build cache: +21 GB, logs: +4 GB"
     *
     * @param  array<int, array{label: string, growth_bytes: int}>  $contributions
     */
    protected function formatDiskUsageMessage(string $mountTarget, float $usedPct, array $contributions): string
    {
        $pct = (int) round($usedPct);

        if (empty($contributions)) {
            return "Disk at {$pct}% on {$mountTarget}";
        }

        $parts = array_map(function (array $c): string {
            $growthGib = $this->formatBytes($c['growth_bytes']);

            return "{$c['label']}: +{$growthGib}";
        }, $contributions);

        $contribString = implode(', ', $parts);

        return "Disk at {$pct}% — {$contribString}";
    }

    /**
     * Format bytes as GiB with integer value (matching mockup format).
     * 35 GB, 21 GB, 4 GB — no decimals.
     */
    protected function formatBytes(int $bytes): string
    {
        $gib = (int) round($bytes / (1024 ** 3));

        return "{$gib} GB";
    }
}
