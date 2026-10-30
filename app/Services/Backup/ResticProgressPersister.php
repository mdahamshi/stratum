<?php

namespace App\Services\Backup;

use App\Models\Backup;
use App\Models\Restore;

class ResticProgressPersister
{
    /**
     * Compute the five progress attributes to persist for a restic poll status.
     *
     * progress_percent is monotonic: a lower status never reduces the stored value.
     *
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    public static function attributes(Backup|Restore $row, array $status): array
    {
        $percentDone = (float) ($status['percent_done'] ?? 0);

        return [
            'progress_percent' => max((float) ($row->progress_percent ?? 0), round($percentDone * 100, 2)),
            'progress_bytes_done' => (int) ($status['bytes_done'] ?? 0),
            'progress_total_bytes' => (int) ($status['total_bytes'] ?? 0),
            'progress_files_done' => (int) ($status['files_done'] ?? 0),
            'progress_total_files' => (int) ($status['total_files'] ?? 0),
        ];
    }
}
