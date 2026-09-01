<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_classification_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('path_signature');
            $table->string('data_nature');
            $table->foreignId('source_classification_resolution_id')
                ->nullable()
                ->constrained('classifications')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'path_signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_classification_corrections');
    }
};
