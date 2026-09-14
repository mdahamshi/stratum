<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_item_size_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('size_bytes');
            $table->timestamp('recorded_at')->useCurrent();
        });

        Schema::create('disk_usage_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('mount_target');
            $table->unsignedBigInteger('used_bytes');
            $table->unsignedBigInteger('total_bytes');
            $table->timestamp('recorded_at')->useCurrent();

            $table->index(['server_id', 'mount_target', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disk_usage_snapshots');
        Schema::dropIfExists('storage_item_size_snapshots');
    }
};
