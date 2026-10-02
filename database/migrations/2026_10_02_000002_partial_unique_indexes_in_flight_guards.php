<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partial unique indexes for one-in-flight guards (P2-6, str-171).
 *
 * Replaces application-level check-then-act guards with database-enforced
 * uniqueness on the exact columns each guard checks. The indexes are partial
 * so they only constrain QUEUED/RUNNING rows — COMPLETED, FAILED, etc. are
 * never blocked.
 *
 * SQLite compat: follows the table-rebuild pattern from harden_domain_schema.php.
 * On SQLite, each affected table is rebuilt from its live DDL with the new
 * index definitions spliced in. On Postgres/MySQL, CREATE UNIQUE INDEX ... WHERE
 * is used directly.
 */
return new class extends Migration
{
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_partial_unique__';

    /**
     * Partial unique index definitions, per table.
     *
     * @return array<string, array<int, array{name: string, columns: array<int, string>, where: string}>>
     */
    private function partialUniqueIndexes(): array
    {
        return [
            'backups' => [
                [
                    'name' => 'ux_backups_server_destination_in_flight',
                    'columns' => ['server_id', 'destination_id'],
                    'where' => "status in ('queued','running')",
                ],
            ],
            'verification_runs' => [
                [
                    'name' => 'ux_verification_runs_server_kind_in_flight',
                    'columns' => ['server_id', 'kind'],
                    'where' => "status in ('queued','running')",
                ],
            ],
            'restores' => [
                // The Restore::executingOn($server) scope matches:
                //   target_server_id = $server->id OR (target_server_id IS NULL AND server_id = $server->id)
                // We mirror this with two partial unique indexes covering the two cases.
                [
                    'name' => 'ux_restores_target_server_in_flight',
                    'columns' => ['target_server_id'],
                    'where' => "target_server_id is not null and status in ('queued','running')",
                ],
                [
                    'name' => 'ux_restores_source_server_in_flight',
                    'columns' => ['server_id'],
                    'where' => "target_server_id is null and status in ('queued','running')",
                ],
            ],
        ];
    }

    public function up(): void
    {
        $indexes = $this->partialUniqueIndexes();
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            foreach ($indexes as $table => $tableIndexes) {
                $this->rebuildSqliteTable($table, $tableIndexes);
            }

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create partial unique indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        foreach ($indexes as $table => $tableIndexes) {
            foreach ($tableIndexes as $index) {
                $columns = implode(', ', array_map(fn (string $c) => '"'.$c.'"', $index['columns']));
                DB::statement(sprintf(
                    'create unique index "%s" on "%s" (%s) where %s',
                    $index['name'],
                    $table,
                    $columns,
                    $index['where'],
                ));
            }
        }
    }

    public function down(): void
    {
        $indexes = $this->partialUniqueIndexes();
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            foreach ($indexes as $table => $tableIndexes) {
                $this->rebuildSqliteTable($table, [], $tableIndexes);
            }

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop partial unique indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        foreach ($indexes as $table => $tableIndexes) {
            foreach ($tableIndexes as $index) {
                DB::statement(sprintf('drop index "%s"', $index['name']));
            }
        }
    }

    /**
     * Rebuild a SQLite table, then create/drop partial unique indexes separately.
     *
     * SQLite does not support partial indexes as table constraints (inside CREATE TABLE).
     * They must be created as separate CREATE INDEX statements. So we:
     * 1. Rebuild the table from its live DDL (unchanged, since we don't splice constraints)
     * 2. Drop any partial unique indexes being removed (using DROP INDEX)
     * 3. Create any partial unique indexes being added (using CREATE INDEX ... WHERE)
     *
     * @param  array<int, array{name: string, columns: array<int, string>, where: string}>  $add
     * @param  array<int, array{name: string, columns: array<int, string>, where: string}>  $remove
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

        // Drop partial unique indexes being removed
        foreach ($remove as $index) {
            DB::statement(sprintf('drop index "%s"', $index['name']));
        }

        // Create partial unique indexes being added
        foreach ($add as $index) {
            $columns = implode(', ', array_map(fn (string $c) => '"'.$c.'"', $index['columns']));
            DB::statement(sprintf(
                'create unique index "%s" on "%s" (%s) where %s',
                $index['name'],
                $table,
                $columns,
                $index['where'],
            ));
        }

        DB::statement('pragma foreign_keys = on');

        if (DB::select('pragma foreign_key_check') !== []) {
            throw new RuntimeException("Rebuilding [{$table}] left foreign key violations behind.");
        }
    }
};
