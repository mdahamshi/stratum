<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('verification_run_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('backup_completed_score')->nullable();
            $table->unsignedTinyInteger('db_dump_integrity_score')->nullable();
            $table->unsignedTinyInteger('persistent_volumes_score')->nullable();
            $table->unsignedTinyInteger('derived_excluded_score')->nullable();
            $table->unsignedTinyInteger('restore_safety_score')->nullable();
            $table->unsignedTinyInteger('verified_restore_score')->nullable();
            $table->boolean('staleness_capped')->default(false);
            $table->unsignedTinyInteger('unknown_data_penalty')->default(0);
            $table->unsignedTinyInteger('total');
            $table->timestamp('calculated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_scores');
    }
};
