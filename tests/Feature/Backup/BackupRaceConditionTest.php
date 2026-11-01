<?php

use App\Enums\BackupStatus;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Database-layer enforcement of the one-in-flight backup guard (P2-6, str-171).
 *
 * The application-level check-then-act guards (BackupRunner, runBackupNow,
 * CreateBackupJob) have a race window between the check and the insert. The
 * partial unique index closes it: a second QUEUED/RUNNING row for the same
 * (server_id, destination_id) throws UniqueConstraintViolationException, which
 * every producer catches and converts to the friendly "already running" path.
 */
function backupRaceAttributes(): array
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'server-'.$server->id,
        'repository_password' => 'secret',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    return [
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ];
}

it('blocks a second in-flight backup row for the same (server, destination) at the database layer', function (): void {
    $attributes = backupRaceAttributes();

    $first = Backup::create($attributes);

    // The racing loser: the index, not the (racy) application check, rejects it.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Backup::create($attributes);
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    // Exactly one in-flight row survives — the winner.
    $inFlight = Backup::where('server_id', $first->server_id)
        ->where('repository_id', $first->repository_id)
        ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
        ->get();

    expect($inFlight)->toHaveCount(1)
        ->and($inFlight->first()->id)->toBe($first->id);
});

it('does not constrain a backup pair whose rows are no longer in flight (the index is partial)', function (): void {
    $attributes = backupRaceAttributes();

    // A COMPLETED row must never hold the guard: the WHERE clause limits the
    // index to QUEUED/RUNNING. A full (non-partial) unique index would throw here.
    Backup::create(array_merge($attributes, ['status' => BackupStatus::COMPLETED, 'completed_at' => now()]));

    $second = Backup::create($attributes);

    expect(Backup::where('server_id', $attributes['server_id'])
        ->where('repository_id', $attributes['repository_id'])
        ->count())->toBe(2);
});

/**
 * These tests exercise runBackupNow at production transaction level (level 0)
 * by committing the RefreshDatabase harness transaction first. This reproduces
 * the PostgreSQL SAVEPOINT error that occurs when raw PDO savepoints are used
 * outside an explicit transaction block (SQLSTATE 25P01).
 */
it('runBackupNow at transaction level 0: happy path queues backup and dispatches job', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    // End the RefreshDatabase harness transaction so we run at level 0 like production
    DB::connection()->commit();

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.plan', ['server' => $server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow')
        ->assertDispatched('toast', text: 'Backup queued', variant: 'success');

    $repository = BackupRepository::where('server_id', $server->id)
        ->where('backup_destination_id', $destination->id)
        ->first();

    // Exactly one QUEUED row for the (server_id, repository_id)
    $rows = Backup::where('server_id', $server->id)
        ->where('repository_id', $repository->id)
        ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
        ->get();

    expect($rows)->toHaveCount(1);
    $queued = $rows->first();
    expect($queued->status)->toBe(BackupStatus::QUEUED)
        ->and($queued->started_at)->toBeNull()
        ->and($queued->plan_id)->toBe($plan->id);

    // Job dispatched with the row's identity
    Queue::assertPushed(RunBackupPlanJob::class, function ($job) use ($plan, $destination, $queued) {
        return $job->planId === $plan->id
            && $job->destinationId === $destination->id
            && $job->backupId === $queued->id;
    });

    // Explicit cleanup: committed rows are durable in the keep-warm test container
    Backup::where('id', $queued->id)->delete();
});

it('runBackupNow at transaction level 0: duplicate in-flight row shows friendly toast and creates no second row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = BackupRepository::create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => 'server-'.$server->id,
        'repository_password' => 'secret',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);

    // Pre-insert the winning QUEUED row (simulates a concurrent request that won)
    $winner = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // End the RefreshDatabase harness transaction so we run at level 0 like production
    DB::connection()->commit();

    $this->actingAs($user);

    Queue::fake();

    Livewire::test('pages::servers.plan', ['server' => $server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow')
        ->assertDispatched('toast', text: 'A backup is already queued or running for this server and destination', variant: 'error');

    // Still exactly one in-flight row — the winner, untouched
    $rows = Backup::where('server_id', $server->id)
        ->where('repository_id', $repository->id)
        ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($winner->id)
        ->and($rows->first()->status)->toBe(BackupStatus::QUEUED);

    // The loser dispatched nothing
    Queue::assertNotPushed(RunBackupPlanJob::class);

    // Explicit cleanup: committed rows are durable in the keep-warm test container
    Backup::where('id', $winner->id)->delete();
});
