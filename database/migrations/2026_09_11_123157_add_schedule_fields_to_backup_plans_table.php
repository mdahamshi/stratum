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
        Schema::table('backup_plans', function (Blueprint $table) {
            $table->boolean('schedule_enabled')->default(true)->after('blocked_reason');
            $table->string('schedule_cron')->default('0 2 * * *')->after('schedule_enabled');
            $table->string('schedule_timezone')->nullable()->after('schedule_cron');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('backup_plans', function (Blueprint $table) {
            $table->dropColumn(['schedule_enabled', 'schedule_cron', 'schedule_timezone']);
        });
    }
};
