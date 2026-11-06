<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('compose_project');
            $table->string('compose_working_dir')->default('');
            $table->timestamp('excluded_at');
            $table->timestamps();

            $table->unique(
                ['server_id', 'compose_project', 'compose_working_dir'],
                'idx_backup_exclusions_server_stack'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_exclusions');
    }
};
