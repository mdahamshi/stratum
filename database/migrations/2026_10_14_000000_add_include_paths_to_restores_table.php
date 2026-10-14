<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->json('include_paths')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->dropColumn('include_paths');
        });
    }
};
