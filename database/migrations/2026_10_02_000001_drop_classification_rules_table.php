<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the dead `classification_rules` table — the second home for the curated
 * rules that `config/classification_rules.php` already owns (AGENTS.md rule 8).
 *
 * `down()` is deliberately empty: a drop is one-way, and the table is not brought
 * back. Note the consequence — `2026_09_30_000001_harden_domain_schema::down()`
 * still rebuilds `classification_rules`, so the rollback chain now ends here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('classification_rules');
    }

    public function down(): void
    {
        //
    }
};
