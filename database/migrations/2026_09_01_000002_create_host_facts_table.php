<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('host_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('os')->nullable();
            $table->string('kernel')->nullable();
            $table->string('docker_version')->nullable();
            $table->json('disk_layout')->nullable();
            $table->boolean('is_proxmox_guest')->default(false);
            $table->string('proxmox_guest_type')->nullable();
            $table->timestamp('probed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('host_facts');
    }
};
