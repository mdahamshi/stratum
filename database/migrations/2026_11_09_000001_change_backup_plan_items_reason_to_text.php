<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_plan_items', function (Blueprint $table) {
            $table->text('reason')->nullable()->change();
        });
    }

    public function down(): void
    {
        // `reason` is intentionally left as `text`: narrowing it back to
        // varchar(255) would fail on rows that already store a combined
        // manual-skip + stack/application-exclusion reason longer than 255
        // characters, and those reasons carry the unskip/re-enable
        // instructions that must not be truncated.
    }
};
