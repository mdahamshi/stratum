<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Index for the finalized-plan loads (AUD-11-10, task #65).
 *
 * - idx_backup_plans_finalized_at (finalized_at):
 *   * VerificationCadence::duePlans():
 *       WHERE finalized_at IS NOT NULL AND blocked_reason IS NULL
 *     (loads the finalized candidate set on each verification tick)
 *   * BackupPlan::latestFinalizedFor():
 *       WHERE server_id = ? AND finalized_at IS NOT NULL
 *       ORDER BY finalized_at DESC NULLS LAST, id DESC
 *     (called per server by the verification/backup schedulers)
 *
 * finalized_at had no index since 2026_09_08_162939 added the column, so the
 * NOT NULL filter and the ORDER BY finalized_at DESC full-sorted the table on
 * a periodic job. Explicit name per the ux_/idx_ convention. Mirrors the
 * backups/verification_runs index pattern for driver branching and the SQLite
 * table rebuild.
 */
return new class extends Migration
{
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_idx_backup_plans__';

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->rebuildSqliteTable('backup_plans', [
                'create index "idx_backup_plans_finalized_at" on "backup_plans" ("finalized_at")',
            ]);

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_backup_plans_finalized_at" on "backup_plans" ("finalized_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->rebuildSqliteTable('backup_plans', [], [
                'drop index "idx_backup_plans_finalized_at"',
            ]);

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_backup_plans_finalized_at"');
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
