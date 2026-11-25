<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->json('compose_warnings')->nullable()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->dropColumn('compose_warnings');
        });
    }
};
