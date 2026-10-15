<?php

use App\Support\Database\SqliteTableRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Index for the PASSED "has this ever succeeded" lookups (AUD-11-07, task #62).
 *
 * - idx_verification_runs_server_kind_status_completed
 *   (server_id, kind, status, completed_at):
 *   * RecoveryScoreCalculator::latestCompletedVerificationRun():
 *       WHERE server_id = ? AND kind = ? AND status = PASSED
 *       ORDER BY completed_at DESC NULLS LAST, id DESC
 *     (called per score at :213, :253, :293)
 *   * VerificationCadence::isDue():
 *       WHERE server_id = ? AND kind = ? AND status = PASSED
 *       AND completed_at BETWEEN ? AND ?
 *
 * The only existing index on the table is the partial unique
 * ux_verification_runs_server_kind_in_flight (server_id, kind) WHERE
 * status IN ('queued','running'); its predicate excludes PASSED rows, so
 * these reads had no usable index and seq-scanned per server.
 *
 * Explicit name per the ux_/idx_ convention. Mirrors the 16m/backups index
 * pattern for driver branching and the SQLite table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $add = [
                'create index "idx_verification_runs_server_kind_status_completed" on "verification_runs" ("server_id", "kind", "status", "completed_at")',
            ];
            SqliteTableRebuild::rebuild('verification_runs', $add, [], DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('create index "idx_verification_runs_server_kind_status_completed" on "verification_runs" ("server_id", "kind", "status", "completed_at")');
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $remove = [
                'drop index "idx_verification_runs_server_kind_status_completed"',
            ];
            SqliteTableRebuild::rebuild('verification_runs', [], $remove, DB::connection()->getName());

            return;
        }

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop indexes on the [{$driver}] driver; this migration only knows sqlite, pgsql and mysql."
            );
        }

        DB::statement('drop index "idx_verification_runs_server_kind_status_completed"');
    }
};
