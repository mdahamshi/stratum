<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('previous_plan_id')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('total_size_bytes')->nullable();
            $table->unsignedBigInteger('required_size_bytes')->nullable();
            $table->unsignedBigInteger('excluded_size_bytes')->nullable();
            $table->unsignedBigInteger('review_size_bytes')->nullable();
            $table->unsignedBigInteger('unknown_size_bytes')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->foreign('previous_plan_id')
                ->references('id')
                ->on('backup_plans')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_plans');
    }
};
