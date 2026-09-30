<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 16m — schema hygiene ahead of the Phase-15a PostgreSQL cutover.
 *
 * Three things, all Postgres-valid and all green on the current SQLite test
 * database:
 *
 *  1. CHECK constraints on the domain enum columns. The allowed values are read
 *     from the PHP enums at migration time rather than written out here, so the
 *     constraint cannot drift from `DataNature`, `Tier`, `Policy` or the status
 *     enums the models cast to. The columns stay `string` columns with an app
 *     level enum cast (see .ai/rules/models.md) — a CHECK is a value domain, not
 *     a native DB enum type, so `data_nature` and `tier` remain separate fields
 *     and are never collapsed into one another.
 *  2. The four hot-path foreign keys that had no index. Laravel's
 *     `foreignId()->constrained()` creates the FK but no index, so every
 *     parent-side lookup scanned.
 *  3. Two cascades that silently erased history become restrictOnDelete. No
 *     delete path may lean on them any more: `restores.backup_id` and
 *     `alerts.storage_item_id` refuse the delete, and anything that still needs
 *     the cleanup has to do it explicitly in code.
 *
 * Portability: PostgreSQL (and MySQL 8.0.16+) support `ALTER TABLE ...
 * ADD/DROP CONSTRAINT`, which is the path taken there. SQLite's ALTER TABLE
 * grammar has no constraint form at all, so on SQLite each table is rebuilt
 * from its own live `sqlite_master` DDL — the procedure the SQLite docs
 * prescribe — copying the rows and replaying the indexes. Reading the DDL back
 * instead of hand-writing it means later add-column migrations stay accounted
 * for. rebuildSqliteTable() documents the ordering this relies on.
 */
return new class extends Migration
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
    private function constrainedColumns(): array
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

    public function up(): void
    {
        Schema::table('storage_item_size_snapshots', function (Blueprint $table): void {
            $table->index('storage_item_id');
        });

        Schema::table('restores', function (Blueprint $table): void {
            $table->index('target_server_id');
        });

        Schema::table('disk_layout_advisories', function (Blueprint $table): void {
            $table->index('storage_item_id');
        });

        Schema::table('backups', function (Blueprint $table): void {
            $table->index(['server_id', 'destination_id', 'status']);
        });

        $this->setForeignDeleteRule('restores', 'backup_id', 'backups', 'restrict');
        $this->setForeignDeleteRule('alerts', 'storage_item_id', 'storage_items', 'restrict');

        // Last, and deliberately: the foreign key flips above rebuild their SQLite
        // tables from a column list, which does not carry table-level CHECK
        // clauses through, so a constraint added first would be silently dropped
        // by them.
        $this->applyEnumCheckConstraints(add: true);
    }

    public function down(): void
    {
        // Mirror of up(), same ordering reason: the constraints go before the
        // foreign key flips, which would rebuild those tables and take the
        // constraints down with them.
        $this->applyEnumCheckConstraints(add: false);

        $this->setForeignDeleteRule('restores', 'backup_id', 'backups', 'cascade');
        $this->setForeignDeleteRule('alerts', 'storage_item_id', 'storage_items', 'cascade');

        Schema::table('backups', function (Blueprint $table): void {
            $table->dropIndex(['server_id', 'destination_id', 'status']);
        });

        Schema::table('disk_layout_advisories', function (Blueprint $table): void {
            $table->dropIndex(['storage_item_id']);
        });

        Schema::table('restores', function (Blueprint $table): void {
            $table->dropIndex(['target_server_id']);
        });

        Schema::table('storage_item_size_snapshots', function (Blueprint $table): void {
            $table->dropIndex(['storage_item_id']);
        });
    }

    /**
     * Add or remove the CHECK constraints, branching on what the driver can do.
     */
    private function applyEnumCheckConstraints(bool $add): void
    {
        $constrained = $this->constrainedColumns();
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            foreach ($constrained as $table => $columns) {
                $clauses = $this->checkClauses($table, $columns);

                $this->rebuildSqliteTable(
                    $table,
                    add: $add ? $clauses : [],
                    remove: $add ? [] : $clauses,
                );
            }

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot constrain enum columns on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        foreach ($constrained as $table => $columns) {
            foreach ($columns as ['column' => $column, 'enum' => $enum]) {
                $name = $this->constraintName($table, $column);

                DB::statement($add
                    ? sprintf('alter table "%s" add constraint "%s" check (%s)', $table, $name, $this->checkExpression($column, $enum))
                    : sprintf('alter table "%s" drop constraint "%s"', $table, $name));
            }
        }
    }

    /**
     * The table-level CHECK clauses for a table, in CREATE TABLE syntax.
     *
     * @param  array<int, array{column: string, enum: class-string<BackedEnum>}>  $columns
     * @return array<int, string>
     */
    private function checkClauses(string $table, array $columns): array
    {
        return array_map(
            fn (array $column): string => sprintf(
                'constraint "%s" check (%s)',
                $this->constraintName($table, $column['column']),
                $this->checkExpression($column['column'], $column['enum']),
            ),
            $columns,
        );
    }

    private function constraintName(string $table, string $column): string
    {
        return 'chk_'.$table.'_'.$column;
    }

    /**
     * The value domain, read off the enum cases so the two cannot drift.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    private function checkExpression(string $column, string $enum): string
    {
        $values = array_map(
            static fn (BackedEnum $case): string => "'".str_replace("'", "''", (string) $case->value)."'",
            $enum::cases(),
        );

        return sprintf('"%s" in (%s)', $column, implode(', ', $values));
    }

    /**
     * Re-point one foreign key at a new ON DELETE rule. On SQLite this is a table
     * rebuild driven by the schema builder, which is why it must not run after the
     * CHECK constraints are in place.
     */
    private function setForeignDeleteRule(string $table, string $column, string $parent, string $rule): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column, $parent, $rule): void {
            $blueprint->dropForeign([$column]);
            $blueprint->foreign($column)->references('id')->on($parent)->onDelete($rule);
        });
    }

    /**
     * Swap a SQLite table for an equivalent one whose definition carries the given
     * CHECK clauses and no longer carries the removed ones.
     *
     * The rebuilt definition is the table's own live DDL with the clauses spliced
     * in, so it keeps every column, default and foreign key that earlier
     * migrations added, and only the table-level CHECK clauses change. Indexes are
     * captured before the drop and replayed after the rename, because DROP TABLE
     * takes them with it.
     *
     * @param  array<int, string>  $add  clauses to splice in
     * @param  array<int, string>  $remove  clauses to splice out, matched verbatim
     */
    private function rebuildSqliteTable(string $table, array $add, array $remove): void
    {
        $definition = DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);

        if (! is_string($definition)) {
            throw new RuntimeException("Cannot rebuild [{$table}]: it has no CREATE TABLE statement in sqlite_master.");
        }

        foreach ($remove as $clause) {
            if (! str_contains($definition, ', '.$clause)) {
                throw new RuntimeException("Cannot rebuild [{$table}]: its definition does not contain [{$clause}].");
            }

            $definition = str_replace(', '.$clause, '', $definition);
        }

        if ($add !== []) {
            $closing = strrpos($definition, ')');

            if ($closing === false) {
                throw new RuntimeException("Cannot rebuild [{$table}]: its CREATE TABLE statement is unterminated.");
            }

            $definition = substr($definition, 0, $closing).', '.implode(', ', $add).substr($definition, $closing);
        }

        $temp = $table.self::SQLITE_TEMP_TABLE_SUFFIX;
        $columns = implode(', ', array_map(
            fn (string $column): string => '"'.$column.'"',
            Schema::getColumnListing($table),
        ));

        $indexes = array_values(array_filter(
            Schema::getIndexes($table),
            fn (array $index): bool => ! $index['primary'],
        ));

        // The drop must not fire ON DELETE actions, and the rename must not rewrite
        // the other tables' references, so enforcement is off for the swap. SQLite
        // migrations are not wrapped in a transaction — the grammar declares no
        // schema transaction support — which is what makes the pragma effective.
        DB::statement('pragma foreign_keys = off');
        DB::statement('drop table if exists "'.$temp.'"');
        DB::statement('create table "'.$temp.'" '.substr($definition, (int) strpos($definition, '(')));
        DB::statement("insert into \"{$temp}\" ({$columns}) select {$columns} from \"{$table}\"");
        DB::statement("drop table \"{$table}\"");
        DB::statement("alter table \"{$temp}\" rename to \"{$table}\"");

        foreach ($indexes as $index) {
            DB::statement(sprintf(
                'create %sindex "%s" on "%s" ("%s")',
                $index['unique'] ? 'unique ' : '',
                $index['name'],
                $table,
                implode('", "', $index['columns']),
            ));
        }

        DB::statement('pragma foreign_keys = on');

        if (DB::select('pragma foreign_key_check') !== []) {
            throw new RuntimeException("Rebuilding [{$table}] left foreign key violations behind.");
        }
    }
};
