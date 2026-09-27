<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `stale_since` records WHEN a row first went stale (is_stale false→true),
     * not merely that it is stale. It is set once at the transition and left
     * alone on later runs so it stays a transition fact, and cleared to null
     * when the mount reappears. Nullable because a row that has never gone
     * stale has no such moment.
     */
    public function up(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->timestamp('stale_since')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->dropColumn('stale_since');
        });
    }
};
