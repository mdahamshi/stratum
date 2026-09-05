<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->string('host_path')->nullable();
            $table->json('cache_dir_hits')->nullable();
            $table->unsignedBigInteger('file_count')->nullable();
            $table->unsignedBigInteger('recently_modified_file_count')->nullable();
            $table->boolean('is_tmpfs')->default(false);
            $table->unique(['server_id', 'mount_path']);
        });
    }

    public function down(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->dropUnique(['server_id', 'mount_path']);
            $table->dropColumn(['host_path', 'cache_dir_hits', 'file_count', 'recently_modified_file_count', 'is_tmpfs']);
        });
    }
};
