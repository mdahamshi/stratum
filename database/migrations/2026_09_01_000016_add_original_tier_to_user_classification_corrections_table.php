<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_classification_corrections', function (Blueprint $table) {
            $table->string('original_tier')->after('data_nature');
        });
    }

    public function down(): void
    {
        Schema::table('user_classification_corrections', function (Blueprint $table) {
            $table->dropColumn('original_tier');
        });
    }
};
