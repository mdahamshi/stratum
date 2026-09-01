<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disk_layout_advisories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_item_id')->constrained()->cascadeOnDelete();
            $table->string('proxmox_guest_type')->nullable();
            $table->string('status');
            $table->string('script_path')->nullable();
            $table->text('script_content')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('confirmed_run_at')->nullable();
            $table->foreignId('last_restore_safety_result_id')
                ->nullable()
                ->constrained('verification_runs')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disk_layout_advisories');
    }
};
