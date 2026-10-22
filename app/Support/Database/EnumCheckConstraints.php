<?php

namespace App\Support\Database;

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The one canonical way a migration touches the domain enum CHECK constraints.
 *
 * Adding a case to one of the enums below used to mean hand-copying the
 * constraint machinery out of 2026_09_30_000001_harden_domain_schema — the
 * pgsql/mysql `ALTER TABLE ... ADD/DROP CONSTRAINT` statements, or the SQLite
 * table rebuild, whose ordering invariants are easy to get wrong. `refresh()`
 * hides all of it: the value domain is read off the enum cases at call time, so
 * the constraint cannot drift from the PHP enum, and the driver branch is taken
 * for the caller.
 *
 *     EnumCheckConstraints::refresh('classifications');   // one table
 *     EnumCheckConstraints::refresh();                    // every constrained table
 *     EnumCheckConstraints::add();                        // first appearance
 *     EnumCheckConstraints::drop();                       // removal
 *
 * `refresh()` means "make the constraints match the enums as they are now":
 * the existing constraint is dropped and re-added with the current value list.
 * It therefore assumes the constraints are already in place — a migration that
 * creates a brand new constrained column from nothing calls `add()` instead,
 * and its `down()` calls `drop()`.
 *
 * Ordering, on SQLite: run this AFTER any foreign-key flip, the other way
 * round. A foreign-key flip is itself a table rebuild driven from a column
 * list, which carries no table-level CHECK clauses through, so it silently
 * drops constraints added before it. `down()` mirrors up(): constraints first,
 * foreign keys second.
 *
 * A CHECK is a value domain, not a native enum type — `data_nature` and `tier`
 * stay separate fields and are never collapsed into one another. A confidence
 * number never changes behaviour, so the constraints are per-column value
 * lists, never per-tier logic.
 */
final class EnumCheckConstraints
{
    /**
     * The scratch table name used while a SQLite table is rebuilt.
     */
    private const SQLITE_TEMP_TABLE_SUFFIX = '__stratum_hygiene__';

    /**
     * The domain enum columns guarded by a CHECK constraint, per table.
     *
     * @return array<string, array<int, array{column: string, enum: class-string<BackedEnum>}>>
     */
    public static function constrained(): array
    {
        return [
            'classification_rules' => [
                ['column' => 'data_nature', 'enum' => DataNature::class],
                ['column' => 'tier', 'enum' => Tier::class],
            ],
            'classifications' => [
                ['column' => 'data_nature', 'enum' => DataNature::class],
                ['column' => 'tier', 'enum' => Tier::class],
            ],
            'backup_plan_items' => [
                ['column' => 'policy', 'enum' => Policy::class],
            ],
            'user_classification_corrections' => [
                ['column' => 'data_nature', 'enum' => DataNature::class],
                ['column' => 'original_tier', 'enum' => Tier::class],
            ],
            'backups' => [
                ['column' => 'status', 'enum' => BackupStatus::class],
            ],
            'restores' => [
                ['column' => 'status', 'enum' => RestoreStatus::class],
            ],
            'verification_runs' => [
                ['column' => 'status', 'enum' => VerificationRunStatus::class],
            ],
            'disk_layout_advisories' => [
                ['column' => 'status', 'enum' => DiskLayoutAdvisoryStatus::class],
            ],
            'servers' => [
                ['column' => 'connection_status', 'enum' => ServerConnectionStatus::class],
            ],
        ];
    }

    /**
     * Make the CHECK constraints match the enums as they are now, dropping and
     * re-adding each one.
     *
     * @param  string|null  $table  a single constrained table, or null for all of them
     * @param  string|null  $connection  a connection other than the default
     */
    public static function refresh(?string $table = null, ?string $connection = null): void
    {
        self::apply(drop: true, add: true, table: $table, connection: $connection);
    }

    /**
     * Add the CHECK constraints to tables that do not carry them yet — the
     * first-appearance case `refresh()` refuses, and what a migration's `up()`
     * calls when the constraint is being introduced.
     *
     * @param  string|null  $table  a single constrained table, or null for all of them
     * @param  string|null  $connection  a connection other than the default
     */
    public static function add(?string $table = null, ?string $connection = null): void
    {
        self::apply(drop: false, add: true, table: $table, connection: $connection);
    }

    /**
     * Drop the CHECK constraints, leaving the columns and rows untouched — the
     * mirror of `add()`, and what a migration's `down()` calls.
     *
     * @param  string|null  $table  a single constrained table, or null for all of them
     * @param  string|null  $connection  a connection other than the default
     */
    public static function drop(?string $table = null, ?string $connection = null): void
    {
        self::apply(drop: true, add: false, table: $table, connection: $connection);
    }

    /**
     * The shared body of refresh()/add()/drop().
     *
     * On SQLite every touched table is rebuilt once, splicing the new clauses in
     * and the old ones out in a single pass; on pgsql/mysql each constraint is
     * altered independently.
     */
    private static function apply(bool $drop, bool $add, ?string $table, ?string $connection): void
    {
        $constrained = self::constrained();
        $tables = self::resolve($constrained, $table);

        $db = DB::connection($connection);
        $driver = $db->getDriverName();

        if ($driver === 'sqlite') {
            foreach ($tables as $name) {
                self::rebuildSqliteTable(
                    $name,
                    add: $add ? self::clausesFor($name) : [],
                    removeColumns: $drop ? array_column($constrained[$name], 'column') : [],
                    connection: $connection,
                );
            }

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot constrain enum columns on the [{$driver}] driver; this helper only knows sqlite, pgsql and mysql."
            );
        }

        foreach ($tables as $name) {
            foreach ($constrained[$name] as ['column' => $column, 'enum' => $enum]) {
                $constraint = self::constraintName($name, $column);

                if ($drop) {
                    $db->statement(sprintf('alter table "%s" drop constraint "%s"', $name, $constraint));
                }

                if ($add) {
                    $db->statement(sprintf(
                        'alter table "%s" add constraint "%s" check (%s)',
                        $name,
                        $constraint,
                        self::checkExpression($column, $enum),
                    ));
                }
            }
        }
    }

    /**
     * The tables a refresh/add/drop call touches, refusing an unknown name.
     *
     * @param  array<string, array<int, array{column: string, enum: class-string<BackedEnum>}>>  $constrained
     * @return array<int, string>
     */
    private static function resolve(array $constrained, ?string $table): array
    {
        if ($table === null) {
            return array_keys($constrained);
        }

        if (! array_key_exists($table, $constrained)) {
            throw new RuntimeException(
                "Cannot touch enum checks on [{$table}]: it is not one of the constrained domain tables (".implode(', ', array_keys($constrained)).').'
            );
        }

        return [$table];
    }

    /**
     * The table-level CHECK clauses for a table, in CREATE TABLE syntax.
     *
     * @return array<int, string>
     */
    public static function clausesFor(string $table): array
    {
        $columns = self::constrained()[$table] ?? null;

        if ($columns === null) {
            throw new RuntimeException("Cannot build enum checks for [{$table}]: it is not one of the constrained domain tables.");
        }

        return array_map(
            fn (array $column): string => sprintf(
                'constraint "%s" check (%s)',
                self::constraintName($table, $column['column']),
                self::checkExpression($column['column'], $column['enum']),
            ),
            $columns,
        );
    }

    public static function constraintName(string $table, string $column): string
    {
        return 'chk_'.$table.'_'.$column;
    }

    /**
     * The value domain, read off the enum cases so the two cannot drift.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function checkExpression(string $column, string $enum): string
    {
        $values = array_map(
            static fn (BackedEnum $case): string => "'".str_replace("'", "''", (string) $case->value)."'",
            $enum::cases(),
        );

        return sprintf('"%s" in (%s)', $column, implode(', ', $values));
    }

    /**
     * Swap a SQLite table for an equivalent one whose definition carries the
     * given CHECK clauses and no longer carries the old ones.
     *
     * The rebuilt definition is the table's own live DDL with the clauses
     * spliced in, so it keeps every column, default and foreign key that earlier
     * migrations added, and only the table-level CHECK clauses change. Indexes
     * are captured VERBATIM from sqlite_master (excluding autoindexes whose
     * sql is NULL) and replayed unchanged after the rename, so partial-index
     * WHERE predicates survive.
     *
     * The old clauses are spliced out by CONSTRAINT NAME rather than by their
     * text, because a refresh is normally triggered by the value list changing
     * — the name is the only part of the clause that survives that.
     *
     * @param  array<int, string>  $add  clauses to splice in
     * @param  array<int, string>  $removeColumns  columns whose clauses to splice out
     * @param  string|null  $connection  a connection other than the default
     */
    private static function rebuildSqliteTable(string $table, array $add, array $removeColumns, ?string $connection): void
    {
        $db = DB::connection($connection);
        $definition = $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

        if (! is_string($definition)) {
            throw new RuntimeException("Cannot rebuild [{$table}]: it has no CREATE TABLE statement in sqlite_master.");
        }

        foreach ($removeColumns as $column) {
            $definition = self::withoutClause($definition, $table, $column);
        }

        if ($add !== []) {
            $closing = strrpos($definition, ')');

            if ($closing === false) {
                throw new RuntimeException("Cannot rebuild [{$table}]: its CREATE TABLE statement is unterminated.");
            }

            $definition = substr($definition, 0, $closing).', '.implode(', ', $add).substr($definition, $closing);
        }

        // Capture ALL existing non-autoindex index definitions VERBATIM
        // Autoindexes (created for UNIQUE/PRIMARY KEY constraints) have sql = NULL
        $indexRows = $db->select(
            "select name, sql from sqlite_master where type = 'index' and tbl_name = ? and name is not null and sql is not null",
            [$table]
        );

        $temp = $table.self::SQLITE_TEMP_TABLE_SUFFIX;
        $builder = Schema::connection($connection);
        $columns = implode(', ', array_map(
            fn (string $column): string => '"'.$column.'"',
            $builder->getColumnListing($table),
        ));

        // The drop must not fire ON DELETE actions, and the rename must not rewrite
        // the other tables' references, so enforcement is off for the swap. SQLite
        // migrations are not wrapped in a transaction — the grammar declares no
        // schema transaction support — which is what makes the pragma effective.
        $db->statement('pragma foreign_keys = off');
        $db->statement('drop table if exists "'.$temp.'"');
        $db->statement('create table "'.$temp.'" '.substr($definition, (int) strpos($definition, '(')));
        $db->statement("insert into \"{$temp}\" ({$columns}) select {$columns} from \"{$table}\"");
        $db->statement("drop table \"{$table}\"");
        $db->statement("alter table \"{$temp}\" rename to \"{$table}\"");

        // Replay each captured index's sql VERBATIM
        // They reference the original table name, which the rename restores
        foreach ($indexRows as $row) {
            $db->statement($row->sql);
        }

        $db->statement('pragma foreign_keys = on');

        if ($db->select('pragma foreign_key_check') !== []) {
            throw new RuntimeException("Rebuilding [{$table}] left foreign key violations behind.");
        }
    }

    /**
     * Splice one named CHECK clause out of a CREATE TABLE definition.
     *
     * Throws rather than silently doing nothing: a refresh that could not find
     * the constraint it is replacing would otherwise leave the old value domain
     * in place and report success.
     */
    private static function withoutClause(string $definition, string $table, string $column): string
    {
        $pattern = '/, constraint "'.preg_quote(self::constraintName($table, $column), '/').'" check \("[^"]+" in \([^)]*\)\)/';
        $stripped = preg_replace($pattern, '', $definition, 1, $removed);

        if (! is_string($stripped) || $removed !== 1) {
            throw new RuntimeException(
                "Cannot rebuild [{$table}]: its definition carries no [".self::constraintName($table, $column).'] check constraint to replace.'
            );
        }

        return $stripped;
    }
}
