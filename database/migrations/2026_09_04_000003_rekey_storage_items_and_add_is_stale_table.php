<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->dropUnique(['server_id', 'mount_path']);

            $table->boolean('is_stale')->default(false);

            $table->unique(['server_id', 'application_id', 'mount_path']);
        });
    }

    public function down(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->dropUnique(['server_id', 'application_id', 'mount_path']);

            $table->dropColumn('is_stale');

            $table->unique(['server_id', 'mount_path']);
        });
    }
};
