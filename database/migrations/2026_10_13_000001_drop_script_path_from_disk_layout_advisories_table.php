<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the vestigial write-only `script_path` column from `disk_layout_advisories`
 * (AUD-03-07). The advisor stores its generated script in `script_content` /
 * `host_script_content` / `guest_script_content`; it never writes a script to disk,
 * so the path column had no reader.
 *
 * `down()` is deliberately empty: a drop is one-way. The column was nullable and set
 * only by the factory (never by production code), so a rollback could not restore any
 * data — fresh databases never have it, and upgraded ones carried only nulls.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('disk_layout_advisories', 'script_path')) {
            Schema::table('disk_layout_advisories', function (Blueprint $table): void {
                $table->dropColumn('script_path');
            });
        }
    }

    public function down(): void
    {
        //
    }
};
