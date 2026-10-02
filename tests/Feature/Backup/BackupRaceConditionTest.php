<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    return [
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'destination_id' => $destination->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ];
}

it('blocks a second in-flight backup row for the same (server, destination) at the database layer', function (): void {
    $attributes = backupRaceAttributes();

    $first = Backup::create($attributes);

    // The racing loser: the index, not the (racy) application check, rejects it.
    expect(fn () => Backup::create($attributes))
        ->toThrow(UniqueConstraintViolationException::class);

    // Exactly one in-flight row survives — the winner.
    $inFlight = Backup::where('server_id', $first->server_id)
        ->where('destination_id', $first->destination_id)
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
        ->where('destination_id', $attributes['destination_id'])
        ->count())->toBe(2);
});
