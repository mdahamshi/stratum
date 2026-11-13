<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * Add MIGRATION to the backups.trigger CHECK constraint.
 *
 * Uses EnumCheckConstraints::refresh() so the value domain is read off the
 * BackupTrigger enum at migration time — no ad-hoc SQL, no drift possible.
 * The MIGRATION case joined the BackupTrigger domain; the constraint must
 * match the enum as it is now.
 */
return new class extends Migration
{
    public function up(): void
    {
        EnumCheckConstraints::refresh('backups');
    }

    public function down(): void
    {
        EnumCheckConstraints::refresh('backups');
    }
};
