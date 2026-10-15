<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Index for the finalized-plan loads (AUD-11-10, task #65).
 *
 * - idx_backup_plans_finalized_at (finalized_at):
 *   * VerificationCadence::duePlans():
 *       WHERE finalized_at IS NOT NULL AND blocked_reason IS NULL
 *     (loads the finalized candidate set on each verification tick)
 *   * BackupPlan::latestFinalizedFor():
 *       WHERE server_id = ? AND finalized_at IS NOT NULL
 *       ORDER BY finalized_at DESC NULLS LAST, id DESC
 *     (called per server by the verification/backup schedulers)
 *
 * finalized_at had no index since 2026_09_08_162939 added the column, so the
 * NOT NULL filter and the ORDER BY finalized_at DESC full-sorted the table on
 * a periodic job. Explicit name per the ux_/idx_ convention. Mirrors the
 * backups/verification_runs index pattern for driver branching and the SQLite
 * table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "idx_backup_plans_finalized_at" on "backup_plans" ("finalized_at")',
            ];
            SqliteTableRebuild::rebuild('backup_plans', $add, [], DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_backup_plans_finalized_at" on "backup_plans" ("finalized_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $remove = [
                'drop index "idx_backup_plans_finalized_at"',
            ];
            SqliteTableRebuild::rebuild('backup_plans', [], $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_backup_plans_finalized_at"');
    }
};
