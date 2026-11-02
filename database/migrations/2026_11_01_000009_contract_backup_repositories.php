<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->purgeOrphans();

            // Replace the old hot-path index on (server_id, destination_id, status)
            // with its repository-keyed successor.
            DB::statement('drop index if exists "backups_server_id_destination_id_status_index"');
            Schema::table('backups', function (Blueprint $table): void {
                $table->index(['server_id', 'repository_id', 'status']);
            });

            // Replace the destination-started index with a repository-started one.
            DB::statement('drop index if exists "idx_backups_destination_started"');
            DB::statement('create index "idx_backups_repository_started" on "backups" ("repository_id", "started_at")');

            Schema::table('backups', function (Blueprint $table): void {
                $table->foreignId('repository_id')->nullable(false)->change();
                $table->dropForeign(['destination_id']);
                $table->dropColumn('destination_id');
            });

            DB::statement('drop index if exists "ux_backups_server_destination_in_flight"');
            DB::statement("create unique index \"ux_backups_server_repository_in_flight\" on \"backups\" (\"server_id\", \"repository_id\") where status in ('queued','running')");

            Schema::table('backup_destinations', function (Blueprint $table): void {
                $table->renameColumn('repository', 'path_prefix');
                $table->dropColumn('repository_password');
            });
        });
    }

    public function purgeOrphans(): void
    {
        DB::table('restores')
            ->whereIn('backup_id', DB::table('backups')->whereNull('repository_id')->pluck('id'))
            ->delete();

        DB::table('backups')->whereNull('repository_id')->delete();
    }

    public function down(): void
    {
        //
    }
};
