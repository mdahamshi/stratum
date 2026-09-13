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
            $table->boolean('verification_enabled')->default(true)->after('schedule_timezone');
            $table->unsignedInteger('verification_integrity_interval_minutes')->nullable()->after('verification_enabled');
            $table->unsignedInteger('verification_restore_interval_minutes')->nullable()->after('verification_integrity_interval_minutes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('backup_plans', function (Blueprint $table) {
            $table->dropColumn([
                'verification_enabled',
                'verification_integrity_interval_minutes',
                'verification_restore_interval_minutes',
            ]);
        });
    }
};
