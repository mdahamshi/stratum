<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_dismissals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('dedup_key');
            $table->timestamps();

            $table->unique(['server_id', 'dedup_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_dismissals');
    }
};
