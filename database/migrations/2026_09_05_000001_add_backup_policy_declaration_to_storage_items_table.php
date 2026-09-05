<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->string('backup_policy_declaration')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('storage_items', function (Blueprint $table) {
            $table->dropColumn('backup_policy_declaration');
        });
    }
};
