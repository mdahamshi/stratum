<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('alert_type');
            $table->foreignId('storage_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('message');
            $table->json('context')->nullable();
            $table->string('dedup_key');
            $table->timestamps();

            $table->index(['dedup_key', 'created_at']);
            $table->index(['server_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
