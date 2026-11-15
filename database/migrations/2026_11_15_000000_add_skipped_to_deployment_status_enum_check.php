<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * Add SKIPPED to the deployments.status CHECK constraint.
 *
 * Uses EnumCheckConstraints::refresh() so the value domain is read off the
 * DeploymentStatus enum at migration time — no ad-hoc SQL, no drift possible.
 */
return new class extends Migration
{
    public function up(): void
    {
        EnumCheckConstraints::refresh('deployments');
    }

    public function down(): void
    {
        EnumCheckConstraints::refresh('deployments');
    }
};
