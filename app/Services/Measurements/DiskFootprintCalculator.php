<?php

namespace App\Services\Measurements;

use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use Illuminate\Support\Collection;

class DiskFootprintCalculator
{
    public function forServer(Server $server): ?int
    {
        $latestPlan = BackupPlan::latestFinalizedFor($server);

        $stagingRoot = $this->getStagingRoot();

        $excludedPrefixes = [
            'overlay',
            'tmpfs',
            'devtmpfs',
            'proc',
            'sysfs',
            'cgroup',
            'lxcfs',
            'loop',
        ];

        $networkTypes = ['nfs', 'nfs4', 'cifs', 'smbfs', '9p'];

        $includedHostPaths = collect();
        if ($latestPlan) {
            $includedHostPaths = $latestPlan->items()
                ->with('storageItem')
                ->where('included', true)
                ->get()
                ->map(function (BackupPlanItem $item) {
                    return $item->storageItem?->host_path;
                })
                ->filter()
                ->values();
        }

        // For each distinct mount_target, take that mount's newest row
        $mountTargets = DiskUsageSnapshot::where('server_id', $server->id)
            ->distinct()
            ->pluck('mount_target');

        if ($mountTargets->isEmpty()) {
            return null;
        }

        $snapshots = collect();
        foreach ($mountTargets as $mountTarget) {
            $newestForMount = DiskUsageSnapshot::where('server_id', $server->id)
                ->where('mount_target', $mountTarget)
                ->max('recorded_at');

            if ($newestForMount === null) {
                continue;
            }

            $snapshot = DiskUsageSnapshot::where('server_id', $server->id)
                ->where('mount_target', $mountTarget)
                ->where('recorded_at', $newestForMount)
                ->first();

            if ($snapshot) {
                $snapshots->push($snapshot);
            }
        }

        // First pass: find which filesystems host included items or staging root
        $relevantFilesystems = collect();
        foreach ($snapshots as $snapshot) {
            $filesystem = $snapshot->filesystem ?? '';
            $mountTarget = $snapshot->mount_target;

            // Check staging root
            if ($stagingRoot !== null && $stagingRoot !== '') {
                if ($this->mountHostsPath($mountTarget, $stagingRoot)) {
                    $relevantFilesystems->push($filesystem);

                    continue;
                }
            }

            // Check included items
            foreach ($includedHostPaths as $includedPath) {
                if (! is_string($includedPath)) {
                    continue;
                }
                if ($this->mountHostsPath($mountTarget, $includedPath)) {
                    $relevantFilesystems->push($filesystem);
                    break;
                }
            }
        }
        $relevantFilesystems = $relevantFilesystems->filter()->unique();

        $candidates = $snapshots->filter(function (DiskUsageSnapshot $snapshot) use ($excludedPrefixes, $networkTypes, $relevantFilesystems): bool {
            $filesystem = $snapshot->filesystem ?? '';

            foreach ($excludedPrefixes as $prefix) {
                if (str_starts_with($filesystem, $prefix)) {
                    return false;
                }
            }

            foreach ($networkTypes as $type) {
                if (str_starts_with(strtolower($filesystem), $type)) {
                    return false;
                }
            }

            if (preg_match('#^(nfs|nfs4|cifs|smbfs|9p)[:/]#i', $filesystem)) {
                return false;
            }

            if ($relevantFilesystems->contains($filesystem)) {
                return true;
            }

            return false;
        });

        if ($candidates->isEmpty()) {
            return null;
        }

        $maxByFilesystem = $candidates->groupBy(function (DiskUsageSnapshot $snapshot): string {
            return $snapshot->filesystem ?? '';
        })->map(function (Collection $group) {
            return $group->max('used_bytes');
        });

        $sum = $maxByFilesystem->sum(function ($used) {
            return is_numeric($used) ? (int) $used : 0;
        });

        return (int) $sum;
    }

    private function getStagingRoot(): ?string
    {
        $value = config('backup.staging_dir');

        return is_string($value) ? $value : null;
    }

    private function mountHostsPath(string $mountTarget, string $hostPath): bool
    {
        if ($mountTarget === '/') {
            return true;
        }

        $mount = rtrim($mountTarget, '/');
        $path = rtrim($hostPath, '/');
        if ($mount === '' || $path === '') {
            return false;
        }
        if ($mount === $path) {
            return true;
        }

        return str_starts_with($path.'/', $mount.'/');
    }
}
