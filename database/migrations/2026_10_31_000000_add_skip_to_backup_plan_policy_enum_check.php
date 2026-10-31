<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * Add SKIP to the backup_plan_items.policy CHECK constraint.
 *
 * Uses EnumCheckConstraints::refresh() so the value domain is read off the
 * Policy enum at migration time — no ad-hoc SQL, no drift possible.
 */
return new class extends Migration
{
    public function up(): void
    {
        EnumCheckConstraints::refresh('backup_plan_items');
    }

    public function down(): void
    {
        EnumCheckConstraints::refresh('backup_plan_items');
    }
};
