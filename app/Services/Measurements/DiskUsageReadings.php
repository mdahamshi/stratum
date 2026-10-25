<?php

namespace App\Services\Measurements;

use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use Illuminate\Support\Collection;

class DiskUsageReadings
{
    /**
     * @return Collection<int, DiskUsageSnapshot>
     */
    public function newestPerMount(Server $server): Collection
    {
        return DiskUsageSnapshot::query()
            ->fromSub(function ($query) use ($server): void {
                $query->from('disk_usage_snapshots')
                    ->selectRaw('
                        disk_usage_snapshots.*,
                        ROW_NUMBER() OVER (
                            PARTITION BY mount_target
                            ORDER BY recorded_at DESC, id DESC
                        ) as rn
                    ')
                    ->where('server_id', $server->id);
            }, 'ranked')
            ->where('rn', 1)
            ->get();
    }
}
