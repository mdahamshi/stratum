<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_run_stacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verification_run_id')->constrained('verification_runs')->cascadeOnDelete();
            $table->string('stack_key');
            $table->string('display_name');
            $table->string('status')->default('pending');
            $table->string('health_check')->nullable();
            $table->integer('rto_seconds')->nullable();
            $table->text('error')->nullable();
            $table->string('failure_class')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['verification_run_id', 'stack_key']);
        });

        Schema::table('verification_run_apps', function (Blueprint $table) {
            $table->foreignId('verification_run_stack_id')
                ->nullable()
                ->constrained('verification_run_stacks')
                ->nullOnDelete();
            $table->index('verification_run_stack_id');
        });
    }

    public function down(): void
    {
        Schema::table('verification_run_apps', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verification_run_stack_id');
        });

        Schema::dropIfExists('verification_run_stacks');
    }
};
