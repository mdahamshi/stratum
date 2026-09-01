<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('backup_plans')->cascadeOnDelete();
            $table->foreignId('storage_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('classification_id')->nullable()->constrained()->nullOnDelete();
            $table->string('policy');
            $table->boolean('included');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'storage_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_plan_items');
    }
};
