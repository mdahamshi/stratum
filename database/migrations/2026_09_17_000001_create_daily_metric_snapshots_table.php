<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_metric_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->datetime('recorded_at');
            $table->unsignedInteger('classified_items');
            $table->unsignedInteger('unknown_items');
            $table->unsignedBigInteger('unknown_bytes')->nullable();
            $table->unsignedBigInteger('included_bytes')->nullable();
            $table->unsignedBigInteger('excluded_bytes')->nullable();
            $table->unsignedInteger('restores_total');
            $table->unsignedInteger('restores_failed');
            $table->unsignedInteger('verification_runs_total');
            $table->unsignedInteger('verification_runs_failed');
            $table->unsignedInteger('avg_rto_seconds')->nullable();
            $table->unsignedInteger('first_backup_seconds')->nullable();

            $table->unique(['server_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_metric_snapshots');
    }
};
