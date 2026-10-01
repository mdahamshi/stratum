<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Support\Database\EnumCheckConstraints;

/*
 * GF-31 — the reusable helper a future enum-case migration calls must generate
 * byte-identical constraint SQL to the shipped migration it was extracted from.
 * Both sides are derived here: the shipped migration's private methods are read
 * by reflection, and no expected string is pasted in from a third copy.
 */

$shippedMigration = fn (): object => require database_path('migrations/2026_09_30_000001_harden_domain_schema.php');

$callShipped = function (object $migration, string $method, mixed ...$arguments): mixed {
    $reflected = new ReflectionMethod($migration, $method);
    $reflected->setAccessible(true);

    return $reflected->invoke($migration, ...$arguments);
};

test('the helper constrains the same tables and columns as the shipped migration', function () use ($shippedMigration, $callShipped): void {
    $shipped = $callShipped($shippedMigration(), 'constrainedColumns');

    $columns = collect(EnumCheckConstraints::constrained())
        ->flatMap(fn (array $columns): array => $columns)
        ->map(fn (array $column): string => $column['column']);

    expect(EnumCheckConstraints::constrained())->toBe($shipped)
        ->and(EnumCheckConstraints::constrained())->toHaveCount(9)
        ->and($columns)->toHaveCount(12);
});

test('the helper generates byte-identical constraint SQL to the shipped migration for every constrained column', function () use ($shippedMigration, $callShipped): void {
    $migration = $shippedMigration();

    foreach ($callShipped($migration, 'constrainedColumns') as $table => $columns) {
        expect(EnumCheckConstraints::clausesFor($table))
            ->toBe($callShipped($migration, 'checkClauses', $table, $columns), "clause SQL drifted for [{$table}]");

        foreach ($columns as ['column' => $column, 'enum' => $enum]) {
            expect(EnumCheckConstraints::checkExpression($column, $enum))
                ->toBe($callShipped($migration, 'checkExpression', $column, $enum), "value domain drifted for [{$table}.{$column}]")
                ->and(EnumCheckConstraints::constraintName($table, $column))
                ->toBe($callShipped($migration, 'constraintName', $table, $column), "constraint name drifted for [{$table}.{$column}]");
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
]);

test('a table outside the constrained set is refused rather than silently refreshed', function (): void {
    expect(fn () => EnumCheckConstraints::refresh('classifications_audit_log'))
        ->toThrow(RuntimeException::class);
});
