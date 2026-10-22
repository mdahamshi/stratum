<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Alert;
use App\Models\Backup;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Models\VerificationRun;
use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 16m — the domain enum columns are guarded at the database level, the four
 * hot-path foreign keys are indexed, and two cascades that silently erased
 * history now refuse the delete instead.
 */

dataset('constrained domain columns', [
    'classifications.data_nature' => ['classifications', 'data_nature', DataNature::class, Classification::class],
    'classifications.tier' => ['classifications', 'tier', Tier::class, Classification::class],
    'backup_plan_items.policy' => ['backup_plan_items', 'policy', Policy::class, BackupPlanItem::class],
    'user_classification_corrections.data_nature' => ['user_classification_corrections', 'data_nature', DataNature::class, UserClassificationCorrection::class],
    'user_classification_corrections.original_tier' => ['user_classification_corrections', 'original_tier', Tier::class, UserClassificationCorrection::class],
    'backups.status' => ['backups', 'status', BackupStatus::class, Backup::class],
    'restores.status' => ['restores', 'status', RestoreStatus::class, Restore::class],
    'verification_runs.status' => ['verification_runs', 'status', VerificationRunStatus::class, VerificationRun::class],
    'disk_layout_advisories.status' => ['disk_layout_advisories', 'status', DiskLayoutAdvisoryStatus::class, DiskLayoutAdvisory::class],
    'servers.connection_status' => ['servers', 'connection_status', ServerConnectionStatus::class, Server::class],
]);

test('a constrained domain column accepts every enum case and rejects a value outside the enum', function (string $table, string $column, string $enum, string $factory): void {
    $row = $factory::factory()->create();

    foreach ($enum::cases() as $case) {
        DB::table($table)->where('id', $row->id)->update([$column => $case->value]);

        expect(DB::table($table)->where('id', $row->id)->value($column))->toBe($case->value);
    }

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation');
    try {
        DB::table($table)->where('id', $row->id)->update([$column => 'not_a_'.$enum]);
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation');

    expect(DB::table($table)->where('id', $row->id)->value($column))->not->toBe('not_a_'.$enum);
})->with('constrained domain columns');

dataset('indexed foreign keys', [
    'storage_item_size_snapshots.(storage_item_id, recorded_at)' => ['storage_item_size_snapshots', ['storage_item_id', 'recorded_at']],
    'restores.target_server_id' => ['restores', ['target_server_id']],
    'disk_layout_advisories.storage_item_id' => ['disk_layout_advisories', ['storage_item_id']],
    'backups.(server_id, destination_id, status)' => ['backups', ['server_id', 'destination_id', 'status']],
    'backups.(plan_id, started_at)' => ['backups', ['plan_id', 'started_at']],
    'backups.(destination_id, started_at)' => ['backups', ['destination_id', 'started_at']],
    'verification_runs.(server_id, kind, status, completed_at)' => ['verification_runs', ['server_id', 'kind', 'status', 'completed_at']],
    'classifications.(storage_item_id, id)' => ['classifications', ['storage_item_id', 'id']],
    'backup_plans.finalized_at' => ['backup_plans', ['finalized_at']],
]);

test('a hot-path foreign key is indexed', function (string $table, array $columns): void {
    $indexes = array_column(Schema::getIndexes($table), 'columns');

    expect($indexes)->toContain($columns);
})->with('indexed foreign keys');

test('deleting a backup that has restores is refused rather than cascading the restore history away', function (): void {
    $restore = Restore::factory()->create();
    $backup = Backup::findOrFail($restore->backup_id);

    // On PostgreSQL, a foreign key violation aborts the transaction.
    // Use a savepoint to isolate the failing delete from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT fk_test_violation');
    try {
        $backup->delete();
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT fk_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT fk_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT fk_test_violation');

    expect(Restore::find($restore->id))->not->toBeNull();
});

test('deleting a storage item that has alerts is refused rather than cascading the alert history away', function (): void {
    $alert = Alert::factory()->withStorageItem()->create();
    $item = StorageItem::findOrFail($alert->storage_item_id);

    // On PostgreSQL, a foreign key violation aborts the transaction.
    // Use a savepoint to isolate the failing delete from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT fk_test_violation');
    try {
        $item->delete();
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT fk_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT fk_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT fk_test_violation');

    expect(StorageItem::find($item->id))->not->toBeNull()
        ->and(Alert::find($alert->id))->not->toBeNull();
});

test('the reusable refresh helper rebuilds the constraints so a valid case passes and a value outside the enum is still rejected', function (): void {
    $conn = DB::connection();
    $now = now();

    $userId = $conn->table('users')->insertGetId([
        'name' => 'Probe', 'email' => 'probe@example.test', 'password' => 'secret',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $serverId = $conn->table('servers')->insertGetId([
        'user_id' => $userId, 'name' => 'Probe', 'hostname' => 'probe.invalid',
        'ssh_user' => 'stratum', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $itemId = $conn->table('storage_items')->insertGetId([
        'server_id' => $serverId, 'name' => 'data', 'mount_path' => '/srv/data',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $classificationId = $conn->table('classifications')->insertGetId([
        'storage_item_id' => $itemId, 'data_nature' => 'derived', 'tier' => 'confident',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $writeNature = fn (string $value): int => $conn->table('classifications')
        ->where('id', $classificationId)->update(['data_nature' => $value]);

    // What a future enum-case migration does: drop and re-add the constraints
    // from the enums as they are now, through the one canonical helper.
    EnumCheckConstraints::refresh('classifications');

    expect($writeNature(DataNature::PERSISTENT->value))->toBe(1);
    expect($conn->table('classifications')->where('id', $classificationId)->value('data_nature'))
        ->toBe(DataNature::PERSISTENT->value);

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = $conn->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation');
    try {
        $writeNature('not_a_nature');
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation');

    expect($conn->table('classifications')->where('id', $classificationId)->value('data_nature'))
        ->toBe(DataNature::PERSISTENT->value);

    $correctionId = $conn->table('user_classification_corrections')->insertGetId([
        'user_id' => $userId, 'path_signature' => 'sig', 'data_nature' => 'persistent',
        'original_tier' => 'confident', 'created_at' => $now, 'updated_at' => $now,
    ]);

    EnumCheckConstraints::refresh('user_classification_corrections');

    // On PostgreSQL, refresh() drops and re-adds the named constraint in place;
    // no rebuild, row copy, or index replay happens.
    expect($conn->table('user_classification_corrections')->where('id', $correctionId)->count())->toBe(1);
    expect(array_column(Schema::getIndexes('user_classification_corrections'), 'columns'))
        ->toContain(['user_id', 'path_signature']);

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = $conn->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation_2');
    try {
        $conn->table('user_classification_corrections')
            ->where('id', $correctionId)->update(['data_nature' => 'not_a_nature']);
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_2');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_2');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation_2');
});

test('rolling the drop migration back and forward again leaves the surviving constraints and every row intact', function (): void {
    $conn = DB::connection();
    $now = now();

    $userId = $conn->table('users')->insertGetId([
        'name' => 'Probe', 'email' => 'probe@example.test', 'password' => 'secret',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $serverId = $conn->table('servers')->insertGetId([
        'user_id' => $userId, 'name' => 'Probe', 'hostname' => 'probe.invalid',
        'ssh_user' => 'stratum', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $itemId = $conn->table('storage_items')->insertGetId([
        'server_id' => $serverId, 'name' => 'data', 'mount_path' => '/srv/data',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $classificationId = $conn->table('classifications')->insertGetId([
        'storage_item_id' => $itemId, 'data_nature' => 'derived', 'tier' => 'confident',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $writeBogusNature = fn () => $conn->table('classifications')
        ->where('id', $classificationId)->update(['data_nature' => 'not_a_nature']);

    expect(Schema::hasTable('classification_rules'))->toBeFalse();

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = $conn->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation');
    try {
        $writeBogusNature();
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation');

    // Roll back the drop-classification-rules migration specifically.
    // Its down() is deliberately empty (one-way drop), so this is a no-op
    // on the table but must not disturb surviving tables/constraints/rows.
    Artisan::call('migrate:rollback', [
        '--path' => 'database/migrations/2026_10_02_000001_drop_classification_rules_table.php',
        '--force' => true,
    ]);

    // A drop is one-way: rolling it back does not bring the dead table back.
    // What it must not do is disturb the tables that survived it.
    expect(Schema::hasTable('classification_rules'))->toBeFalse();

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = $conn->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation_2');
    try {
        $writeBogusNature();
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_2');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_2');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation_2');

    expect($conn->table('classifications')->where('id', $classificationId)->count())->toBe(1);

    // Re-apply the drop migration (should be a no-op on an absent table and
    // still leave the surviving constraints and rows exactly as they were).
    Artisan::call('migrate', [
        '--path' => 'database/migrations/2026_10_02_000001_drop_classification_rules_table.php',
        '--force' => true,
    ]);

    // The drop is re-runnable: re-applying it is a no-op on an absent table and
    // still leaves the surviving constraints and rows exactly as they were.
    expect(Schema::hasTable('classification_rules'))->toBeFalse();

    // On PostgreSQL, a CHECK constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing query from the test's outer
    // transaction (managed by Laravel's RefreshDatabase).
    $pdo = $conn->getPdo();
    $pdo->exec('SAVEPOINT enum_test_violation_3');
    try {
        $writeBogusNature();
        throw new Exception('Expected QueryException was not thrown');
    } catch (QueryException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_3');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT enum_test_violation_3');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT enum_test_violation_3');

    expect($conn->table('classifications')->where('id', $classificationId)->value('data_nature'))->toBe('derived');
});
