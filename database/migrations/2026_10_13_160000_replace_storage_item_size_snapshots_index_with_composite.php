<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_idx_storage_item_size_snapshots__';

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->rebuildSqliteTable('storage_item_size_snapshots', [
                'create index "idx_storage_item_size_snapshots_storage_item_id_recorded_at" on "storage_item_size_snapshots" ("storage_item_id", "recorded_at")',
            ], [
                'drop index "storage_item_size_snapshots_storage_item_id_index"',
            ]);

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
            $this->rebuildSqliteTable('storage_item_size_snapshots', [], [
                'drop index "idx_storage_item_size_snapshots_storage_item_id_recorded_at"',
                'create index "storage_item_size_snapshots_storage_item_id_index" on "storage_item_size_snapshots" ("storage_item_id")',
            ]);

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

    /**
     * Rebuild a SQLite table, then create/drop indexes separately.
     *
     * SQLite does not support CREATE INDEX IF NOT EXISTS in all versions,
     * and DROP INDEX IF EXISTS is also not universally supported. We rebuild
     * the table to add/drop the indexes cleanly.
     *
     * @param  array<int, string>  $add  CREATE INDEX statements to run after rebuild
     * @param  array<int, string>  $remove  DROP INDEX statements to run before rebuild
     */
    private function rebuildSqliteTable(string $table, array $add = [], array $remove = []): void
    {
        $definition = DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

        if (! is_string($definition)) {
            throw new RuntimeException("Cannot rebuild [{$table}]: it has no CREATE TABLE statement in sqlite_master.");
        }

        $temp = $table.self::SQLITE_TEMP_TABLE_SUFFIX;
        $columns = implode(', ', array_map(
            fn (string $column): string => '"'.$column.'"',
            Schema::getColumnListing($table),
        ));

        // Capture ALL existing indexes so they replay
        $indexes = array_values(array_filter(
            Schema::getIndexes($table),
            fn (array $index): bool => ! $index['primary'],
        ));

        DB::statement('pragma foreign_keys = off');
        DB::statement('drop table if exists "'.$temp.'"');
        DB::statement('create table "'.$temp.'" '.substr($definition, (int) strpos($definition, '(')));
        DB::statement("insert into \"{$temp}\" ({$columns}) select {$columns} from \"{$table}\"");
        DB::statement("drop table \"{$table}\"");
        DB::statement("alter table \"{$temp}\" rename to \"{$table}\"");

        // Replay all captured indexes (these are regular indexes, not partial)
        foreach ($indexes as $index) {
            DB::statement(sprintf(
                'create %sindex "%s" on "%s" ("%s")',
                $index['unique'] ? 'unique ' : '',
                $index['name'],
                $table,
                implode('", "', $index['columns']),
            ));
        }

        // Drop indexes being removed after replay (so they don't get recaptured)
        foreach ($remove as $statement) {
            DB::statement($statement);
        }

        // Create indexes being added
        foreach ($add as $statement) {
            DB::statement($statement);
        }

        DB::statement('pragma foreign_keys = on');

        if (DB::select('pragma foreign_key_check') !== []) {
            throw new RuntimeException("Rebuilding [{$table}] left foreign key violations behind.");
        }
    }
};
