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
            $table->timestamp('finalized_at')->nullable()->after('generated_at');
            $table->string('blocked_reason')->nullable()->after('finalized_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('backup_plans', function (Blueprint $table) {
            $table->dropColumn(['finalized_at', 'blocked_reason']);
        });
    }
};
