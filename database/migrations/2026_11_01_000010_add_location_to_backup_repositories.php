<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_repositories', function (Blueprint $table): void {
            $table->string('driver', 32)->nullable();
            $table->string('endpoint', 2048)->nullable();
            $table->string('bucket', 255)->nullable();
            $table->string('region', 64)->nullable();
        });

        DB::statement('update backup_repositories r set driver = d.driver, endpoint = d.endpoint, bucket = d.bucket, region = d.region from backup_destinations d where d.id = r.backup_destination_id');

        Schema::table('backup_repositories', function (Blueprint $table): void {
            $table->string('driver', 32)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('backup_repositories', function (Blueprint $table): void {
            $table->dropColumn(['driver', 'endpoint', 'bucket', 'region']);
        });
    }
};
