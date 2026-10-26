<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->boolean('deploy_after_restore')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table) {
            $table->dropColumn('deploy_after_restore');
        });
    }
};
