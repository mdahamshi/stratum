<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restore_id')->constrained()->cascadeOnDelete();
            $table->string('project', 191);
            $table->string('status', 20)->default('pending');
            $table->string('phase', 20)->nullable();
            $table->string('deploy_path', 1024)->nullable();
            $table->text('error')->nullable();
            $table->text('log_tail')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['restore_id', 'project']);
        });

        EnumCheckConstraints::add('deployments');
    }

    public function down(): void
    {
        EnumCheckConstraints::drop('deployments');
        Schema::dropIfExists('deployments');
    }
};
