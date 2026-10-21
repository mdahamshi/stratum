<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * Add CANCELED to the backups.status CHECK constraint.
 *
 * Uses EnumCheckConstraints::refresh() so the value domain is read off the
 * BackupStatus enum at migration time — no ad-hoc SQL, no drift possible.
 * The partial unique index on (server_id, destination_id) where status in
 * ('queued','running') is intentionally NOT touched: CANCELED is a terminal
 * status and must sit outside the one-in-flight guard (see docs/backup-model.md §D6).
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
