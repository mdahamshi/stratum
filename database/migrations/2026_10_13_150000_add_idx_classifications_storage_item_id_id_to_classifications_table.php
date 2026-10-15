<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Composite index for the "latest classification per storage item" read (AUD-11-08, task #63).
 *
 * - idx_classifications_storage_item_id_id (storage_item_id, id):
 *   * ClassificationResolution::latestFor():
 *       WHERE storage_item_id = ? ORDER BY id DESC LIMIT 1
 *     (called per item in BackupPlanBuilder.php:90, classification page)
 *   * BackupPlanBuilder::build(): iterates storage items, fetches latest classification each
 *
 * The existing FK index on storage_item_id alone (from foreignId()->constrained())
 * covers the WHERE clause but not the ORDER BY id DESC. The composite index
 * covers both the equality filter and the ordering, avoiding a filesort/seq-scan
 * per storage item.
 *
 * Explicit name per the ux_/idx_ convention. Mirrors the 16m/backups/verification_runs
 * index pattern for driver branching and the SQLite table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "idx_classifications_storage_item_id_id" on "classifications" ("storage_item_id", "id")',
            ];
            SqliteTableRebuild::rebuild('classifications', $add, [], DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_classifications_storage_item_id_id" on "classifications" ("storage_item_id", "id")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $remove = [
                'drop index "idx_classifications_storage_item_id_id"',
            ];
            SqliteTableRebuild::rebuild('classifications', [], $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_classifications_storage_item_id_id"');
    }
};
