<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('mount_path');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('mounted_by')->nullable();
            $table->timestamps();

            $table->index('mount_path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_items');
    }
};
