<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Support\Database\EnumCheckConstraints;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Check if a CHECK constraint exists on a table.
 */
$constraintExists = function (string $table, string $constraint): bool {
    $driver = DB::connection()->getDriverName();

    if ($driver === 'pgsql') {
        $row = DB::selectOne(
            'select exists (select 1 from pg_constraint where conname = ? and conrelid = ?::regclass) as constraint_exists',
            [$constraint, $table],
        );

        return (bool) ($row->constraint_exists ?? false);
    }

    $row = DB::selectOne(
        'select exists (select 1 from information_schema.TABLE_CONSTRAINTS where TABLE_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ?) as constraint_exists',
        [DB::connection()->getDatabaseName(), $table, $constraint],
    );

    return (bool) ($row->constraint_exists ?? false);
};

/*
 * GF-31 — `EnumCheckConstraints` is the one canonical way a migration touches
 * the domain enum CHECK constraints. The shipped harden migration calls the
 * helper (`add()`/`drop()`) rather than keeping a private copy, so the drift
 * risk that the byte-identical comparison guarded against is gone by
 * construction; these tests pin what the helper installs.
 */

$shippedMigration = fn (): object => require database_path('migrations/2026_09_30_000001_harden_domain_schema.php');

test('the shipped migration delegates to the helper instead of keeping a private copy', function () use ($shippedMigration): void {
    $migration = $shippedMigration();

    expect(method_exists($migration, 'constrainedColumns'))->toBeFalse()
        ->and(method_exists($migration, 'checkClauses'))->toBeFalse()
        ->and(method_exists($migration, 'checkExpression'))->toBeFalse()
        ->and(method_exists($migration, 'constraintName'))->toBeFalse()
        ->and(method_exists($migration, 'applyEnumCheckConstraints'))->toBeFalse();

    $source = file_get_contents(database_path('migrations/2026_09_30_000001_harden_domain_schema.php'));

    expect($source)->toContain('EnumCheckConstraints::add()')
        ->and($source)->toContain('EnumCheckConstraints::drop()');
});

test('the helper constrains the domain tables and columns the shipped migration installs', function (): void {
    $expected = [
        'classification_rules' => ['data_nature', 'tier'],
        'classifications' => ['data_nature', 'tier'],
        'backup_plan_items' => ['policy'],
        'user_classification_corrections' => ['data_nature', 'original_tier'],
        'backups' => ['status', 'trigger', 'phase'],
        'restores' => ['status'],
        'verification_runs' => ['status'],
        'disk_layout_advisories' => ['status'],
        'servers' => ['connection_status'],
        'deployments' => ['status', 'phase'],
    ];

    $actual = array_map(
        static fn (array $columns): array => array_column($columns, 'column'),
        EnumCheckConstraints::constrained(),
    );

    expect($actual)->toBe($expected)
        ->and(EnumCheckConstraints::constrained())->toHaveCount(10)
        ->and(array_sum(array_map('count', $expected)))->toBe(16);
});

test('every constrained column gets one named check constraint', function (): void {
    foreach (EnumCheckConstraints::constrained() as $table => $columns) {
        foreach ($columns as $index => $column) {
            $constraint = EnumCheckConstraints::constraintName($table, $column['column']);
            $expectedExpression = EnumCheckConstraints::checkExpression($column['column'], $column['enum']);

            expect($constraint)->toBe(sprintf('chk_%s_%s', $table, $column['column']))
                ->and($expectedExpression)->toStartWith(sprintf('"%s" in (', $column['column']));
        }
    }
});

test('the generated value domain is the enum own case list, so a new case cannot drift from the constraint', function (string $column, string $enum): void {
    $expected = array_map(
        static fn (BackedEnum $case): string => "'".$case->value."'",
        $enum::cases(),
    );

    expect(EnumCheckConstraints::checkExpression($column, $enum))
        ->toBe(sprintf('"%s" in (%s)', $column, implode(', ', $expected)));
})->with([
    'classifications.data_nature' => ['data_nature', DataNature::class],
    'classifications.tier' => ['tier', Tier::class],
    'backup_plan_items.policy' => ['policy', Policy::class],
    'backups.status' => ['status', BackupStatus::class],
    'restores.status' => ['status', RestoreStatus::class],
    'verification_runs.status' => ['status', VerificationRunStatus::class],
    'disk_layout_advisories.status' => ['status', DiskLayoutAdvisoryStatus::class],
    'servers.connection_status' => ['connection_status', ServerConnectionStatus::class],
    'deployments.status' => ['status', DeploymentStatus::class],
    'deployments.phase' => ['phase', DeploymentPhase::class],
]);

test('a table outside the constrained set is refused rather than silently refreshed', function (): void {
    expect(fn () => EnumCheckConstraints::refresh('classifications_audit_log'))
        ->toThrow(RuntimeException::class);
});

test('trigger migration rollback preserves backups.status constraint while dropping trigger constraint', function () use ($constraintExists): void {
    // The test runs inside the RefreshDatabase transaction - all migrations are already applied
    // Load and run the trigger migration's down() to simulate rollback
    $triggerMigration = require database_path('migrations/2026_10_24_120000_add_trigger_to_backups_table.php');
    $triggerMigration->down();

    // Verify chk_backups_status still exists (was NOT dropped)
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    // Verify chk_backups_trigger was dropped
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeFalse();

    // Run up() again to re-add the trigger column and its constraint
    $triggerMigration->up();

    // Verify both constraints exist again
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeTrue();
});

test('EnumCheckConstraints can drop a single column constraint', function () use ($constraintExists): void {
    // The test runs inside the RefreshDatabase transaction - all migrations are already applied
    // Both constraints (status and trigger) already exist on the backups table

    // Verify both backups constraints exist
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeTrue();

    // Drop only the trigger constraint
    EnumCheckConstraints::drop('backups', 'trigger');

    // Verify status constraint still exists, trigger is gone
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeFalse();
});

test('add() is idempotent: calling add twice does not throw and leaves exactly one constraint per column', function () use ($constraintExists): void {
    // Both constraints already exist from migrations

    // First add() call - should not throw even though constraints exist
    EnumCheckConstraints::add('backups');

    // Second add() call - should also not throw
    EnumCheckConstraints::add('backups');

    // Verify exactly one of each constraint exists
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeTrue();
});

test('drop() is idempotent: calling drop twice does not throw', function () use ($constraintExists): void {
    // Both constraints already exist from migrations

    // First drop() call
    EnumCheckConstraints::drop('backups');

    // Verify both constraints are dropped
    expect($constraintExists('backups', 'chk_backups_status'))->toBeFalse();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeFalse();

    // Second drop() call - should not throw even though constraints are already gone
    EnumCheckConstraints::drop('backups');

    // Verify constraints are still gone
    expect($constraintExists('backups', 'chk_backups_status'))->toBeFalse();
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeFalse();
});

test('add() skips missing columns: with trigger column dropped, add does not throw and installs status constraint', function () use ($constraintExists): void {
    // Both constraints already exist from migrations

    // Drop the trigger column (simulate a migration that removes the column)
    DB::statement('alter table "backups" drop column "trigger"');

    // Verify the column is gone
    expect(Schema::hasColumn('backups', 'trigger'))->toBeFalse();

    // add() should not throw and should install only the status constraint
    EnumCheckConstraints::add('backups');

    // Verify status constraint exists
    expect($constraintExists('backups', 'chk_backups_status'))->toBeTrue();
    // Verify trigger constraint does NOT exist (column was missing, so skipped)
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeFalse();

    // Restore the trigger column for other tests
    DB::statement('alter table "backups" add column "trigger" varchar(255) not null default \'manual\'');
    // Re-add the trigger constraint
    EnumCheckConstraints::add('backups');
    expect($constraintExists('backups', 'chk_backups_trigger'))->toBeTrue();
});
