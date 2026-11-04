<?php

namespace Tests\Unit\Backup;

use App\Models\Backup;
use App\Models\Restore;
use App\Services\Backup\ResticProgressPersister;
use Tests\TestCase;

class ResticProgressPersisterTest extends TestCase
{
    public function test_backup_holding_50_fed_percent_done_0_40_keeps_50_and_maps_bytes_and_files(): void
    {
        $row = Backup::factory()->make(['progress_percent' => 50.00, 'server_id' => 1, 'plan_id' => 1, 'repository_id' => 1]);

        $attributes = ResticProgressPersister::attributes($row, [
            'percent_done' => 0.40,
            'bytes_done' => 512,
            'total_bytes' => 1024,
            'files_done' => 5,
            'total_files' => 10,
        ]);

        $this->assertSame([
            'progress_percent' => 50.0,
            'progress_bytes_done' => 512,
            'progress_total_bytes' => 1024,
            'progress_files_done' => 5,
            'progress_total_files' => 10,
        ], $attributes);
    }

    public function test_backup_holding_10_fed_percent_done_0_60_returns_60(): void
    {
        $row = Backup::factory()->make(['progress_percent' => 10.00, 'server_id' => 1, 'plan_id' => 1, 'repository_id' => 1]);

        $attributes = ResticProgressPersister::attributes($row, [
            'percent_done' => 0.60,
        ]);

        $this->assertSame(60.0, $attributes['progress_percent']);
    }

    public function test_restore_holding_50_fed_percent_done_0_40_keeps_50(): void
    {
        $row = Restore::factory()->make(['progress_percent' => 50.00, 'server_id' => 1, 'backup_id' => 1]);

        $attributes = ResticProgressPersister::attributes($row, [
            'percent_done' => 0.40,
        ]);

        $this->assertSame(50.0, $attributes['progress_percent']);
    }
}
