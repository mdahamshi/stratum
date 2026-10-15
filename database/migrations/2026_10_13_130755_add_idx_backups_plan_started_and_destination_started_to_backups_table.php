<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for per-plan/scheduler lookups (AUD-11-06, task #61).
 *
 * - idx_backups_plan_started (plan_id, started_at):
 *   * plans page latestBackup(): $plan->backups()->orderByRaw('started_at desc nulls last, id desc')->first()
 *   * DuePlanScheduler day-window arm: WHERE plan_id = ? AND started_at BETWEEN ? AND ?
 * - idx_backups_destination_started (destination_id, started_at):
 *   * destinations page backupHistory(): orderByRaw('started_at desc nulls last, id desc')
 *   * destinations page latestBackupSummary(): destination->backups()->orderByRaw('started_at desc nulls last, id desc')->first()
 *
 * Explicit names per the ux_/idx_ convention. Mirrors the 16m index pattern
 * (harden_domain_schema.php) for driver branching and SQLite table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "idx_backups_plan_started" on "backups" ("plan_id", "started_at")',
                'create index "idx_backups_destination_started" on "backups" ("destination_id", "started_at")',
            ];
            SqliteTableRebuild::rebuild('backups', $add, [], DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_backups_plan_started" on "backups" ("plan_id", "started_at")');
        DB::statement('create index "idx_backups_destination_started" on "backups" ("destination_id", "started_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $remove = [
                'drop index "idx_backups_plan_started"',
                'drop index "idx_backups_destination_started"',
            ];
            SqliteTableRebuild::rebuild('backups', [], $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_backups_plan_started"');
        DB::statement('drop index "idx_backups_destination_started"');
    }
};
