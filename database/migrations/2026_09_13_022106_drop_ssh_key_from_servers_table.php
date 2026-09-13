<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Drops the legacy `ssh_key` column from the `servers` table if it exists.
     * This column was removed by rewriting the original create migration (b8fe2a4),
     * but old dev databases that ran the previous version still carry it.
     */
    public function up(): void
    {
        if (Schema::hasColumn('servers', 'ssh_key')) {
            Schema::table('servers', function (Blueprint $table) {
                $table->dropColumn('ssh_key');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * No inverse: the original column was a nullable text field with no default,
     * and re-adding it would not restore any data (the column was already empty
     * on all upgraded databases). Fresh databases never had it.
     */
    public function down(): void
    {
        // Intentionally left blank — see class docblock.
    }
};
