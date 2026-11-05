<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_run_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verification_run_id')->constrained('verification_runs')->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('applications')->nullOnDelete();
            $table->string('application_name');
            $table->string('status')->default('pending');
            $table->string('health_check')->nullable();
            $table->unsignedInteger('rto_seconds')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['verification_run_id', 'application_id']);
            $table->index('verification_run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_run_apps');
    }
};
