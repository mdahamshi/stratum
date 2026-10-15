<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replace the single-column index on storage_item_size_snapshots.storage_item_id
 * with a composite index (storage_item_id, recorded_at) for growth/prune queries.
 *
 * Queries covered (StorageMeasurementStore.php):
 * - itemGrowthOver(): WHERE storage_item_id = ? AND recorded_at >= ? ORDER BY recorded_at
 * - pruneItemSnapshots(): WHERE storage_item_id = ? AND recorded_at < ?
 *
 * The sibling table disk_usage_snapshots already has (server_id, mount_target, recorded_at).
 *
 * Explicit name per the idx_ convention.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "idx_storage_item_size_snapshots_storage_item_id_recorded_at" on "storage_item_size_snapshots" ("storage_item_id", "recorded_at")',
            ];
            $remove = [
                'drop index "storage_item_size_snapshots_storage_item_id_index"',
            ];
            SqliteTableRebuild::rebuild('storage_item_size_snapshots', $add, $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "storage_item_size_snapshots_storage_item_id_index"');
        DB::statement('create index "idx_storage_item_size_snapshots_storage_item_id_recorded_at" on "storage_item_size_snapshots" ("storage_item_id", "recorded_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "storage_item_size_snapshots_storage_item_id_index" on "storage_item_size_snapshots" ("storage_item_id")',
            ];
            $remove = [
                'drop index "idx_storage_item_size_snapshots_storage_item_id_recorded_at"',
            ];
            SqliteTableRebuild::rebuild('storage_item_size_snapshots', $add, $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_storage_item_size_snapshots_storage_item_id_recorded_at"');
        DB::statement('create index "storage_item_size_snapshots_storage_item_id_index" on "storage_item_size_snapshots" ("storage_item_id")');
    }
};
