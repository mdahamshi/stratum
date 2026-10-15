<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/*
 * The shared SqliteTableRebuild must preserve partial index WHERE predicates
 * across a table rebuild. Six shipped migrations held private copies of a
 * flawed rebuildSqliteTable that captured indexes via Schema::getIndexes(),
 * which cannot represent a partial index — the WHERE predicate was dropped and
 * the replay turned `... where status in ('queued','running')` into a FULL
 * unique index, which then refused historical (failed) rows.
 */

test('full migrate leg: every rebuild leaves the partial unique indexes carrying their WHERE predicates', function (): void {
    $connection = 'sqlite_rebuild_probe';
    $path = storage_path('framework/testing/sqlite-rebuild-probe.sqlite');

    @unlink($path);
    touch($path);

    config(['database.connections.'.$connection => [
        'driver' => 'sqlite',
        'database' => $path,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    try {
        Artisan::call('migrate', ['--database' => $connection, '--force' => true]);

        $conn = DB::connection($connection);

        $indexes = [
            'ux_backups_server_destination_in_flight',
            'ux_verification_runs_server_kind_in_flight',
        ];

        foreach ($indexes as $index) {
            $rows = $conn->select('select sql from sqlite_master where name = ?', [$index]);

            // The index survived every rebuild (its sqlite_master row is preserved)...
            expect($rows)->toHaveCount(1);

            $sql = (string) $rows[0]->sql;

            // ...and it still constrains only in-flight rows, not history.
            expect(strtolower($sql))->toContain("status in ('queued','running')");
        }
    } finally {
        DB::purge($connection);
        @unlink($path);
    }
});

test('direct-call leg: rebuilding with duplicate failed rows completes, keeps the rows, and replays the partial index predicate', function (): void {
    $connection = 'sqlite_rebuild_direct_probe';
    $path = storage_path('framework/testing/sqlite-rebuild-direct-probe.sqlite');

    @unlink($path);
    touch($path);

    config(['database.connections.'.$connection => [
        'driver' => 'sqlite',
        'database' => $path,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    try {
        $conn = DB::connection($connection);

        $conn->statement('
            create table "verification_runs" (
                "id" integer primary key autoincrement,
                "server_id" integer not null,
                "kind" text not null,
                "status" text not null,
                "completed_at" datetime null,
                "created_at" datetime not null,
                "updated_at" datetime not null
            )
        ');

        $conn->statement('
            create unique index "ux_verification_runs_server_kind_in_flight"
            on "verification_runs" ("server_id", "kind")
            where status in (\'queued\',\'running\')
        ');

        $conn->statement('
            create index "idx_verification_runs_server_id" on "verification_runs" ("server_id")
        ');

        // Two historical failed runs sharing one (server_id, kind) pair: legal
        // under the partial index, fatal under the full unique index the legacy
        // capture-and-replay produced.
        $now = now()->toDateTimeString();
        $conn->table('verification_runs')->insert([
            ['server_id' => 1, 'kind' => 'backup', 'status' => 'failed', 'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['server_id' => 1, 'kind' => 'backup', 'status' => 'failed', 'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ]);

        expect($conn->table('verification_runs')->count())->toBe(2);

        SqliteTableRebuild::rebuild('verification_runs', [], [], $connection);

        expect($conn->table('verification_runs')->count())->toBe(2);

        $uxSql = $conn->scalar(
            "select sql from sqlite_master where name = 'ux_verification_runs_server_kind_in_flight'"
        );
        expect((string) $uxSql)->not->toBe('')
            ->and(strtolower((string) $uxSql))->toContain("status in ('queued','running')");

        $regularSql = $conn->scalar(
            "select sql from sqlite_master where name = 'idx_verification_runs_server_id'"
        );
        expect(strtolower((string) $regularSql))->toContain('create index');
    } finally {
        DB::purge($connection);
        @unlink($path);
    }
});

test('rebuild fails closed when the table has no CREATE TABLE statement in sqlite_master', function (): void {
    $connection = 'sqlite_rebuild_missing_probe';
    $path = storage_path('framework/testing/sqlite-rebuild-missing-probe.sqlite');

    @unlink($path);
    touch($path);

    config(['database.connections.'.$connection => [
        'driver' => 'sqlite',
        'database' => $path,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    try {
        expect(fn () => SqliteTableRebuild::rebuild('nonexistent_table', [], [], $connection))
            ->toThrow(RuntimeException::class, 'Cannot rebuild [nonexistent_table]: it has no CREATE TABLE statement in sqlite_master.');
    } finally {
        DB::purge($connection);
        @unlink($path);
    }
});

test('rebuild refuses to leave foreign key violations behind', function (): void {
    $connection = 'sqlite_rebuild_fk_probe';
    $path = storage_path('framework/testing/sqlite-rebuild-fk-probe.sqlite');

    @unlink($path);
    touch($path);

    config(['database.connections.'.$connection => [
        'driver' => 'sqlite',
        'database' => $path,
        'prefix' => '',
        'foreign_key_constraints' => false,
    ]]);

    try {
        $conn = DB::connection($connection);

        $conn->statement('create table "parents" ("id" integer primary key, "name" text)');
        $conn->statement('create table "children" ("id" integer primary key, "parent_id" integer not null, foreign key (parent_id) references parents(id))');

        $conn->statement('insert into "parents" ("id", "name") values (1, "parent")');
        $conn->statement('insert into "children" ("id", "parent_id") values (1, 999)');

        expect(fn () => SqliteTableRebuild::rebuild('children', [], [], $connection))
            ->toThrow(RuntimeException::class, 'Rebuilding [children] left foreign key violations behind.');
    } finally {
        DB::purge($connection);
        @unlink($path);
    }
});
