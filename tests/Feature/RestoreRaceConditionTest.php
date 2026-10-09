<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Database-layer enforcement of the one-in-flight restore guard (P2-6, str-171).
 *
 * `Restore::executingOn($server)` matches a set-target row via target_server_id
 * OR a null-target row via server_id — the two partial unique indexes mirror
 * exactly those two cases, so the DB rejects what the application-level guard
 * (RunMigrationJob Guard 7) could only check racy.
 */
function restoreRaceAttributes(): array
{
    $server = Server::factory()->create();
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    return [
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
    ];
}

it('blocks a second null-target in-flight restore for the same source server', function (): void {
    $attributes = restoreRaceAttributes();

    $first = Restore::create($attributes);

    // The racing loser: rejected by ux_restores_source_server_in_flight.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Restore::create($attributes);
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    expect(Restore::where('server_id', $first->server_id)
        ->whereNull('target_server_id')
        ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
        ->count())->toBe(1);
});

it('blocks a second set-target in-flight restore for the same target server', function (): void {
    $attributes = restoreRaceAttributes();
    $target = Server::factory()->create();
    $first = Restore::create(array_merge($attributes, ['target_server_id' => $target->id]));

    // The racing loser: rejected by ux_restores_target_server_in_flight.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Restore::create(array_merge($attributes, ['target_server_id' => $target->id]));
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    expect(Restore::where('target_server_id', $target->id)
        ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
        ->count())->toBe(1);
});

it('does not constrain a restore pair whose rows are no longer in flight (the index is partial)', function (): void {
    $attributes = restoreRaceAttributes();

    // Two COMPLETED null-target restores on the same server are history, not
    // in-flight runs — the WHERE clause must leave them unconstrained.
    Restore::create(array_merge($attributes, ['status' => RestoreStatus::COMPLETED, 'completed_at' => now()]));
    Restore::create(array_merge($attributes, ['status' => RestoreStatus::COMPLETED, 'completed_at' => now()]));

    expect(Restore::where('server_id', $attributes['server_id'])
        ->whereNull('target_server_id')
        ->count())->toBe(2);
});
