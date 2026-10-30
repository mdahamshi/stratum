<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->decimal('progress_percent', 5, 2)->nullable()->after('status');
            $table->unsignedBigInteger('progress_bytes_done')->nullable()->after('progress_percent');
            $table->unsignedBigInteger('progress_total_bytes')->nullable()->after('progress_bytes_done');
            $table->unsignedInteger('progress_files_done')->nullable()->after('progress_total_bytes');
            $table->unsignedInteger('progress_total_files')->nullable()->after('progress_files_done');
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->dropColumn([
                'progress_percent',
                'progress_bytes_done',
                'progress_total_bytes',
                'progress_files_done',
                'progress_total_files',
            ]);
        });
    }
};
