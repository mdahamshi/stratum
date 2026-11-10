<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_plan_items', function (Blueprint $table) {
            $table->string('deploy_source_path')->nullable()->after('excludes');
        });
    }

    public function down(): void
    {
        Schema::table('backup_plan_items', function (Blueprint $table) {
            $table->dropColumn('deploy_source_path');
        });
    }
};
