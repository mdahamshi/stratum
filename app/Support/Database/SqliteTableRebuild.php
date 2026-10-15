<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Shared SQLite table rebuild that preserves partial index WHERE predicates.
 *
 * Six shipped migrations previously held private copies of a flawed
 * rebuildSqliteTable that captured indexes via Schema::getIndexes() —
 * which discards WHERE predicates on partial indexes — then replayed them
 * as full indexes. This class captures the verbatim CREATE INDEX statements
 * from sqlite_master (excluding autoindexes which have NULL sql) and replays
 * them unchanged after the table rename, so partial indexes keep their
 * predicates.
 *
 * Usage:
 *   SqliteTableRebuild::rebuild('verification_runs', $add, $remove, $connection);
 */
final class SqliteTableRebuild
{
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_rebuild__';

    /**
     * Rebuild a SQLite table so its verbatim index definitions (including
     * partial-index WHERE predicates) replay onto the swapped-in table.
     *
     * @param  array<int, string>  $addStatements  CREATE INDEX statements to run after replay
     * @param  array<int, string>  $removeStatements  DROP INDEX statements to run after replay
     * @param  string|null  $connection  a connection other than the default
     */
    public static function rebuild(string $table, array $addStatements = [], array $removeStatements = [], ?string $connection = null): void
    {
        $db = DB::connection($connection);

        // Capture the live CREATE TABLE definition
        $definition = $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

        if (! is_string($definition)) {
            throw new RuntimeException("Cannot rebuild [{$table}]: it has no CREATE TABLE statement in sqlite_master.");
        }

        // Capture ALL existing non-autoindex index definitions VERBATIM
        // Autoindexes (created for UNIQUE/PRIMARY KEY constraints) have sql = NULL
        $indexRows = $db->select(
            "select name, sql from sqlite_master where type = 'index' and tbl_name = ? and name is not null and sql is not null",
            [$table]
        );

        $temp = $table.self::SQLITE_TEMP_TABLE_SUFFIX;
        $columns = implode(', ', array_map(
            fn (string $column): string => '"'.$column.'"',
            Schema::connection($connection)->getColumnListing($table),
        ));

        // Disable FK enforcement for the swap
        $db->statement('pragma foreign_keys = off');

        // Drop any leftover temp table
        $db->statement('drop table if exists "'.$temp.'"');

        // Create temp table from the live CREATE TABLE definition
        $parenPos = strpos($definition, '(');
        if ($parenPos === false) {
            throw new RuntimeException("Cannot rebuild [{$table}]: its CREATE TABLE statement is malformed.");
        }
        $db->statement('create table "'.$temp.'" '.substr($definition, $parenPos));

        // Copy rows over the column list
        $db->statement("insert into \"{$temp}\" ({$columns}) select {$columns} from \"{$table}\"");

        // Drop the original table
        $db->statement("drop table \"{$table}\"");

        // Rename temp to original
        $db->statement("alter table \"{$temp}\" rename to \"{$table}\"");

        // Replay each captured index's sql VERBATIM
        // They reference the original table name, which the rename restores
        foreach ($indexRows as $row) {
            $db->statement($row->sql);
        }

        // Drop indexes being removed (after replay so they don't get recaptured)
        foreach ($removeStatements as $statement) {
            $db->statement($statement);
        }

        // Create indexes being added
        foreach ($addStatements as $statement) {
            $db->statement($statement);
        }

        // Re-enable FK enforcement
        $db->statement('pragma foreign_keys = on');

        // Verify no FK violations remain
        if ($db->select('pragma foreign_key_check') !== []) {
            throw new RuntimeException("Rebuilding [{$table}] left foreign key violations behind.");
        }
    }
}
