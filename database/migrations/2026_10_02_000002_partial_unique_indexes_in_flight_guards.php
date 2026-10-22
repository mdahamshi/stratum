<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partial unique indexes for one-in-flight guards (P2-6, str-171).
 *
 * Replaces application-level check-then-act guards with database-enforced
 * uniqueness on the exact columns each guard checks. The indexes are partial
 * so they only constrain QUEUED/RUNNING rows — COMPLETED, FAILED, etc. are
 * never blocked.
 *
 * On PostgreSQL/MySQL, CREATE UNIQUE INDEX ... WHERE is used directly.
 */
return new class extends Migration
{
    /**
     * Partial unique index definitions, per table.
     *
     * @return array<string, array<int, array{name: string, columns: array<int, string>, where: string}>>
     */
    private function partialUniqueIndexes(): array
    {
        return [
            'backups' => [
                [
                    'name' => 'ux_backups_server_destination_in_flight',
                    'columns' => ['server_id', 'destination_id'],
                    'where' => "status in ('queued','running')",
                ],
            ],
            'verification_runs' => [
                [
                    'name' => 'ux_verification_runs_server_kind_in_flight',
                    'columns' => ['server_id', 'kind'],
                    'where' => "status in ('queued','running')",
                ],
            ],
            'restores' => [
                // The Restore::executingOn($server) scope matches:
                //   target_server_id = $server->id OR (target_server_id IS NULL AND server_id = $server->id)
                // We mirror this with two partial unique indexes covering the two cases.
                [
                    'name' => 'ux_restores_target_server_in_flight',
                    'columns' => ['target_server_id'],
                    'where' => "target_server_id is not null and status in ('queued','running')",
                ],
                [
                    'name' => 'ux_restores_source_server_in_flight',
                    'columns' => ['server_id'],
                    'where' => "target_server_id is null and status in ('queued','running')",
                ],
            ],
        ];
    }

    public function up(): void
    {
        $indexes = $this->partialUniqueIndexes();
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot create partial unique indexes on the [{$driver}] driver; this migration only knows pgsql and mysql."
            );
        }

        foreach ($indexes as $table => $tableIndexes) {
            foreach ($tableIndexes as $index) {
                $columns = implode(', ', array_map(fn (string $c) => '"'.$c.'"', $index['columns']));
                DB::statement(sprintf(
                    'create unique index "%s" on "%s" (%s) where %s',
                    $index['name'],
                    $table,
                    $columns,
                    $index['where'],
                ));
            }
        }
    }

    public function down(): void
    {
        $indexes = $this->partialUniqueIndexes();
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException(
                "Cannot drop partial unique indexes on the [{$driver}] driver; this migration only knows pgsql and mysql."
            );
        }

        foreach ($indexes as $table => $tableIndexes) {
            foreach ($tableIndexes as $index) {
                DB::statement(sprintf('drop index "%s"', $index['name']));
            }
        }
    }
};
