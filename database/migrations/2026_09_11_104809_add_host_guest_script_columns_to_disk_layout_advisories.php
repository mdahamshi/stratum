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
        Schema::table('disk_layout_advisories', function (Blueprint $table) {
            $table->text('host_script_content')->nullable()->after('script_content');
            $table->text('guest_script_content')->nullable()->after('host_script_content');
            $table->timestamp('host_confirmed_at')->nullable()->after('guest_script_content');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('disk_layout_advisories', function (Blueprint $table) {
            $table->dropColumn(['host_script_content', 'guest_script_content', 'host_confirmed_at']);
        });
    }
};
