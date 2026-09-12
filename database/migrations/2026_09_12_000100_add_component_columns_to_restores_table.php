<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->boolean('restore_databases')->default(false);
            $table->boolean('restore_persistent')->default(false);
            $table->text('error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->dropColumn(['restore_databases', 'restore_persistent', 'error']);
        });
    }
};
