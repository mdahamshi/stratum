<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * Add CANCELED to the verification_runs.status CHECK constraint.
 *
 * Uses EnumCheckConstraints::refresh() so the value domain is read off the
 * VerificationRunStatus enum at migration time — no ad-hoc SQL, no drift possible.
 * The partial unique in-flight index on (server_id, kind) where status in
 * ('queued','running') is intentionally NOT touched: CANCELED is a terminal
 * status and must sit outside the one-in-flight guard.
 */
return new class extends Migration
{
    public function up(): void
    {
        EnumCheckConstraints::refresh('verification_runs');
    }

    public function down(): void
    {
        EnumCheckConstraints::refresh('verification_runs');
    }
};
