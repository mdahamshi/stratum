<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->string('phase', 20)->nullable()->after('status');
            $table->decimal('progress_percent', 5, 2)->nullable()->after('phase');
            $table->unsignedBigInteger('progress_bytes_done')->nullable()->after('progress_percent');
            $table->unsignedBigInteger('progress_total_bytes')->nullable()->after('progress_bytes_done');
            $table->unsignedInteger('progress_files_done')->nullable()->after('progress_total_bytes');
            $table->unsignedInteger('progress_total_files')->nullable()->after('progress_files_done');
        });

        EnumCheckConstraints::add('backups');
    }

    public function down(): void
    {
        EnumCheckConstraints::drop('backups', 'phase');

        Schema::table('backups', function (Blueprint $table): void {
            $table->dropColumn([
                'phase',
                'progress_percent',
                'progress_bytes_done',
                'progress_total_bytes',
                'progress_files_done',
                'progress_total_files',
            ]);
        });
    }
};
