<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Async server scan state (§1.7 "decide which": a queued job + loading state
     * won over a synchronous probe in the request cycle).
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->string('connection_status')->default('pending')->after('preferred_backup_destination_id');
            $table->text('last_scan_error')->nullable()->after('connection_status');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['connection_status', 'last_scan_error']);
        });
    }
};
