<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_facts', function (Blueprint $table) {
            $table->json('proxmox_storage_pools')->nullable()->after('proxmox_guest_type');
        });
    }

    public function down(): void
    {
        Schema::table('host_facts', function (Blueprint $table) {
            $table->dropColumn('proxmox_storage_pools');
        });
    }
};
