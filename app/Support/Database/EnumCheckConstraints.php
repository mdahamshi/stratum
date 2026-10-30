<?php

namespace App\Support\Database;

use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\DataNature;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use BackedEnum;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The one canonical way a migration touches the domain enum CHECK constraints.
 *
 * Adding a case to one of the enums below used to mean hand-copying the
 * constraint machinery out of 2026_09_30_000001_harden_domain_schema — the
 * pgsql/mysql `ALTER TABLE ... ADD/DROP CONSTRAINT` statements. `refresh()`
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
 * A CHECK is a value domain, not a native enum type — `data_nature` and `tier`
 * stay separate fields and are never collapsed into one another. A confidence
 * number never changes behaviour, so the constraints are per-column value
 * lists, never per-tier logic.
 */
final class EnumCheckConstraints
{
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
                ['column' => 'trigger', 'enum' => BackupTrigger::class],
                ['column' => 'phase', 'enum' => BackupPhase::class],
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
            'deployments' => [
                ['column' => 'status', 'enum' => DeploymentStatus::class],
                ['column' => 'phase', 'enum' => DeploymentPhase::class],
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
     * @param  string|null  $column  a single constrained column on that table, or null for all of them
     * @param  string|null  $connection  a connection other than the default
     */
    public static function drop(?string $table = null, ?string $column = null, ?string $connection = null): void
    {
        self::apply(drop: true, add: false, table: $table, column: $column, connection: $connection);
    }

    /**
     * The shared body of refresh()/add()/drop().
     *
     * On pgsql/mysql each constraint is altered independently. Idempotency is
     * existence-based: a constraint that is known to be absent is skipped on drop
     * and a constraint that is known to be present is skipped on add, so a real
     * failure (bad expression, permissions) still throws — only known-absent /
     * known-present constraints are skipped.
     */
    private static function apply(bool $drop, bool $add, ?string $table, ?string $column = null, ?string $connection = null): void
    {
        $constrained = self::constrained();
        $tables = self::resolve($constrained, $table);

        $db = DB::connection($connection);
        $driver = $db->getDriverName();

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot constrain enum columns on the [{$driver}] driver; this helper only knows pgsql and mysql."
            );
        }

        foreach ($tables as $name) {
            foreach ($constrained[$name] as ['column' => $col, 'enum' => $enum]) {
                // If a specific column was requested, skip others
                if ($column !== null && $col !== $column) {
                    continue;
                }

                if (! Schema::hasColumn($name, $col)) {
                    continue;
                }

                $constraint = self::constraintName($name, $col);

                if ($drop && self::constraintExists($name, $constraint, $db)) {
                    $db->statement(sprintf('alter table "%s" drop constraint "%s"', $name, $constraint));
                }

                if ($add && ! self::constraintExists($name, $constraint, $db)) {
                    $db->statement(sprintf(
                        'alter table "%s" add constraint "%s" check (%s)',
                        $name,
                        $constraint,
                        self::checkExpression($col, $enum),
                    ));
                }
            }
        }
    }

    /**
     * Whether the named CHECK constraint already exists on the live schema.
     *
     * pgsql consults pg_constraint; mysql consults information_schema.TABLE_CONSTRAINTS.
     * The driver guard in apply() already fired before this is reached, so no
     * other driver can land here — there is nothing to return for one.
     */
    private static function constraintExists(string $table, string $constraint, Connection $db): bool
    {
        $driver = $db->getDriverName();

        if ($driver === 'pgsql') {
            $row = $db->selectOne(
                'select exists (select 1 from pg_constraint where conname = ? and conrelid = ?::regclass) as constraint_exists',
                [$constraint, $table],
            );

            return (bool) ($row->constraint_exists ?? false);
        }

        $row = $db->selectOne(
            'select exists (select 1 from information_schema.TABLE_CONSTRAINTS where TABLE_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ?) as constraint_exists',
            [$db->getDatabaseName(), $table, $constraint],
        );

        return (bool) ($row->constraint_exists ?? false);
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
}
