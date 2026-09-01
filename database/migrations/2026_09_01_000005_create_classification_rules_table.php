<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classification_rules', function (Blueprint $table) {
            $table->id();
            $table->string('application_slug');
            $table->string('path_pattern');
            $table->string('data_nature');
            $table->string('tier');
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('reason');
            $table->timestamps();

            $table->unique(['application_slug', 'path_pattern']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('classification_rules');
    }
};
