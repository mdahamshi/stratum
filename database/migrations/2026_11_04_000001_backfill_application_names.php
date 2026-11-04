<?php

use App\Services\StorageDiscovery\ApplicationNamingBackfill;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ApplicationNamingBackfill::class)->run();
    }

    public function down(): void
    {
        //
    }
};
