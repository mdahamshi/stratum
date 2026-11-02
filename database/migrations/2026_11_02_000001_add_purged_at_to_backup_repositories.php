<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_repositories', function (Blueprint $table): void {
            $table->timestamp('purged_at')->nullable()->after('last_check_status');
        });
    }

    public function down(): void
    {
        Schema::table('backup_repositories', function (Blueprint $table): void {
            $table->dropColumn('purged_at');
        });
    }
};
