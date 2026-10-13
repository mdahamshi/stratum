<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 16m — schema hygiene ahead of the Phase-15a PostgreSQL cutover.
 *
 * Three things, all Postgres-valid and all green on the current SQLite test
 * database:
 *
 *  1. CHECK constraints on the domain enum columns, installed through
 *     `EnumCheckConstraints` — the one canonical way a migration touches them.
 *     The helper reads the allowed values off the PHP enums at migration time,
 *     so the constraint cannot drift from `DataNature`, `Tier`, `Policy` or the
 *     status enums the models cast to, and it owns the pgsql/mysql `ALTER TABLE`
 *     branch and the SQLite table rebuild. The columns stay `string` columns
 *     with an app level enum cast (see .ai/rules/models.md) — a CHECK is a value
 *     domain, not a native DB enum type, so `data_nature` and `tier` remain
 *     separate fields and are never collapsed into one another.
 *  2. The four hot-path foreign keys that had no index. Laravel's
 *     `foreignId()->constrained()` creates the FK but no index, so every
 *     parent-side lookup scanned.
 *  3. Two cascades that silently erased history become restrictOnDelete. No
 *     delete path may lean on them any more: `restores.backup_id` and
 *     `alerts.storage_item_id` refuse the delete, and anything that still needs
 *     the cleanup has to do it explicitly in code.
 *
 * Portability: `EnumCheckConstraints::add()`/`drop()` take the pgsql/mysql
 * `ALTER TABLE ... ADD/DROP CONSTRAINT` path there; on SQLite the helper rebuilds
 * each table from its own live `sqlite_master` DDL — the procedure the SQLite
 * docs prescribe — copying the rows and replaying the indexes. Reading the DDL
 * back instead of hand-writing it means later add-column migrations stay
 * accounted for, and the helper documents the ordering this relies on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_item_size_snapshots', function (Blueprint $table): void {
            $table->index('storage_item_id');
        });

        Schema::table('restores', function (Blueprint $table): void {
            $table->index('target_server_id');
        });

        Schema::table('disk_layout_advisories', function (Blueprint $table): void {
            $table->index('storage_item_id');
        });

        Schema::table('backups', function (Blueprint $table): void {
            $table->index(['server_id', 'destination_id', 'status']);
        });

        $this->setForeignDeleteRule('restores', 'backup_id', 'backups', 'restrict');
        $this->setForeignDeleteRule('alerts', 'storage_item_id', 'storage_items', 'restrict');

        // Last, and deliberately: the foreign key flips above rebuild their SQLite
        // tables from a column list, which does not carry table-level CHECK
        // clauses through, so a constraint added first would be silently dropped
        // by them.
        EnumCheckConstraints::add();
    }

    public function down(): void
    {
        // Mirror of up(), same ordering reason: the constraints go before the
        // foreign key flips, which would rebuild those tables and take the
        // constraints down with them.
        EnumCheckConstraints::drop();

        $this->setForeignDeleteRule('restores', 'backup_id', 'backups', 'cascade');
        $this->setForeignDeleteRule('alerts', 'storage_item_id', 'storage_items', 'cascade');

        Schema::table('backups', function (Blueprint $table): void {
            $table->dropIndex(['server_id', 'destination_id', 'status']);
        });

        Schema::table('disk_layout_advisories', function (Blueprint $table): void {
            $table->dropIndex(['storage_item_id']);
        });

        Schema::table('restores', function (Blueprint $table): void {
            $table->dropIndex(['target_server_id']);
        });

        Schema::table('storage_item_size_snapshots', function (Blueprint $table): void {
            $table->dropIndex(['storage_item_id']);
        });
    }

    /**
     * Re-point one foreign key at a new ON DELETE rule. On SQLite this is a table
     * rebuild driven by the schema builder, which is why it must not run after the
     * CHECK constraints are in place.
     */
    private function setForeignDeleteRule(string $table, string $column, string $parent, string $rule): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column, $parent, $rule): void {
            $blueprint->dropForeign([$column]);
            $blueprint->foreign($column)->references('id')->on($parent)->onDelete($rule);
        });
    }
};
