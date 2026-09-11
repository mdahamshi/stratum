<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->unsignedInteger('keep_daily')->default(7)->after('repository_password');
            $table->unsignedInteger('keep_weekly')->default(4)->after('keep_daily');
            $table->unsignedInteger('keep_monthly')->default(12)->after('keep_weekly');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('backup_destinations', function (Blueprint $table) {
            $table->dropColumn(['keep_daily', 'keep_weekly', 'keep_monthly']);
        });
    }
};
