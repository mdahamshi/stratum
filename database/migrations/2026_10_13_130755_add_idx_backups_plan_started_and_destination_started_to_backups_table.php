<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for per-plan/scheduler lookups (AUD-11-06, task #61).
 *
 * - idx_backups_plan_started (plan_id, started_at):
 *   * plans page latestBackup(): $plan->backups()->orderByRaw('started_at desc nulls last, id desc')->first()
 *   * DuePlanScheduler day-window arm: WHERE plan_id = ? AND started_at BETWEEN ? AND ?
 * - idx_backups_destination_started (destination_id, started_at):
 *   * destinations page backupHistory(): orderByRaw('started_at desc nulls last, id desc')
 *   * destinations page latestBackupSummary(): destination->backups()->orderByRaw('started_at desc nulls last, id desc')->first()
 *
 * Explicit names per the ux_/idx_ convention. Mirrors the 16m index pattern
 * (harden_domain_schema.php) for driver branching and SQLite table rebuild.
 */
return new class extends Migration
{
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_idx_backups__';

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->rebuildSqliteTable('backups', [
                'create index "idx_backups_plan_started" on "backups" ("plan_id", "started_at")',
                'create index "idx_backups_destination_started" on "backups" ("destination_id", "started_at")',
            ]);

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_backups_plan_started" on "backups" ("plan_id", "started_at")');
        DB::statement('create index "idx_backups_destination_started" on "backups" ("destination_id", "started_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->rebuildSqliteTable('backups', [], [
                'drop index "idx_backups_plan_started"',
                'drop index "idx_backups_destination_started"',
            ]);

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_backups_plan_started"');
        DB::statement('drop index "idx_backups_destination_started"');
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
