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
        'backups' => ['status', 'trigger'],
        'restores' => ['status'],
        'verification_runs' => ['status'],
        'disk_layout_advisories' => ['status'],
        'servers' => ['connection_status'],
    ];

    $actual = array_map(
        static fn (array $columns): array => array_column($columns, 'column'),
        EnumCheckConstraints::constrained(),
    );

    expect($actual)->toBe($expected)
        ->and(EnumCheckConstraints::constrained())->toHaveCount(9)
        ->and(array_sum(array_map('count', $expected)))->toBe(13);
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
]);

test('a table outside the constrained set is refused rather than silently refreshed', function (): void {
    expect(fn () => EnumCheckConstraints::refresh('classifications_audit_log'))
        ->toThrow(RuntimeException::class);
});
