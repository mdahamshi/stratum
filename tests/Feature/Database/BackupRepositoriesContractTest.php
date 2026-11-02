<?php

use App\Models\Backup;
use App\Models\BackupRepository;
use App\Models\Restore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('backup_destinations has path_prefix and retention defaults but no repository columns', function (): void {
    expect(Schema::hasColumn('backup_destinations', 'path_prefix'))->toBeTrue();
    expect(Schema::hasColumn('backup_destinations', 'keep_daily'))->toBeTrue();
    expect(Schema::hasColumn('backup_destinations', 'keep_weekly'))->toBeTrue();
    expect(Schema::hasColumn('backup_destinations', 'keep_monthly'))->toBeTrue();
    expect(Schema::hasColumn('backup_destinations', 'repository'))->toBeFalse();
    expect(Schema::hasColumn('backup_destinations', 'repository_password'))->toBeFalse();
});

it('backups has a non-null repository_id and no destination_id', function (): void {
    expect(Schema::hasColumn('backups', 'repository_id'))->toBeTrue();
    expect(Schema::hasColumn('backups', 'destination_id'))->toBeFalse();

    $column = DB::selectOne(
        "select is_nullable from information_schema.columns where table_name = 'backups' and column_name = 'repository_id'"
    );

    expect($column->is_nullable)->toBe('NO');
});

it('the in-flight partial unique index is on server and repository', function (): void {
    $newIndex = DB::selectOne(
        "select 1 as present from pg_indexes where tablename = 'backups' and indexname = 'ux_backups_server_repository_in_flight'"
    );
    $oldIndex = DB::selectOne(
        "select 1 as present from pg_indexes where tablename = 'backups' and indexname = 'ux_backups_server_destination_in_flight'"
    );

    expect($newIndex)->not->toBeNull();
    expect($oldIndex)->toBeNull();
});

it('the backup factory pins a repository', function (): void {
    $backup = Backup::factory()->create();

    expect($backup->repository_id)->not->toBeNull();
    expect($backup->repository)->toBeInstanceOf(BackupRepository::class);
});

it('backup_repositories pins the account location', function (): void {
    expect(Schema::hasColumn('backup_repositories', 'driver'))->toBeTrue();
    expect(Schema::hasColumn('backup_repositories', 'endpoint'))->toBeTrue();
    expect(Schema::hasColumn('backup_repositories', 'bucket'))->toBeTrue();
    expect(Schema::hasColumn('backup_repositories', 'region'))->toBeTrue();

    $column = DB::selectOne(
        "select is_nullable from information_schema.columns where table_name = 'backup_repositories' and column_name = 'driver'"
    );

    expect($column->is_nullable)->toBe('NO');
});

it('purgeOrphans deletes only orphan backups and restores', function (): void {
    $migration = require database_path('migrations/2026_11_01_000009_contract_backup_repositories.php');

    DB::statement('alter table backups alter column repository_id drop not null');

    $linkedBackup = Backup::factory()->create();
    $linkedRestore = Restore::factory()->create(['backup_id' => $linkedBackup->id]);

    $orphanBackup = Backup::factory()->create();
    DB::table('backups')->where('id', $orphanBackup->id)->update(['repository_id' => null]);
    $orphanRestore = Restore::factory()->create(['backup_id' => $orphanBackup->id]);

    $migration->purgeOrphans();

    expect(Backup::find($orphanBackup->id))->toBeNull();
    expect(Restore::find($orphanRestore->id))->toBeNull();
    expect(Backup::find($linkedBackup->id))->not->toBeNull();
    expect(Restore::find($linkedRestore->id))->not->toBeNull();
});
