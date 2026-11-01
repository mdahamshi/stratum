<?php

use App\Enums\BackupStatus;
use App\Jobs\CreateBackupJob;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\StaleInFlightBackupReaper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * CANCELED terminal status tests (task-197).
 *
 * Validates the three invariants from docs/backup-model.md D6 [RUN APPROVED 2026-10-21]:
 * (a) CANCELED does not satisfy the one-in-flight guard — the partial unique index
 *     predicate is `status in ('queued','running')`, so a CANCELED row frees the
 *     (server, destination) pair immediately.
 * (b) CANCELED does not block the once-per-day scheduler guard — same treatment as FAILED.
 * (c) StaleInFlightBackupReaper never touches CANCELED rows — its scope is QUEUED+RUNNING only.
 */
it('round-trips a Backup with status CANCELED through the cast and check constraint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::CANCELED,
        'started_at' => now()->subHour(),
        'completed_at' => now(),
        'manifest' => ['cancelled_by' => 'operator', 'reason' => 'maintenance window'],
    ]);

    $fresh = $backup->fresh();

    expect($fresh->status)->toBe(BackupStatus::CANCELED)
        ->and($fresh->status->value)->toBe('canceled')
        ->and($fresh->status->label())->toBe('Canceled')
        ->and($fresh->status->badgeColor())->toBe('amber')
        ->and($fresh->manifest['cancelled_by'])->toBe('operator');
});

it('allows a second QUEUED backup for the same (server, destination) when a CANCELED row exists (partial unique index)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    // Create a CANCELED row — this must NOT be blocked by the partial unique index
    Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::CANCELED,
        'started_at' => now()->subHour(),
        'completed_at' => now(),
        'manifest' => ['cancelled_by' => 'operator'],
    ]);

    // Now create a QUEUED row for the same pair — must succeed
    $queued = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    expect(Backup::where('server_id', $server->id)
        ->where('repository_id', backup_repository_for($server, $destination)->id)
        ->count())->toBe(2);

    expect($queued->status)->toBe(BackupStatus::QUEUED);
});

it('StaleInFlightBackupReaper leaves a CANCELED row older than the reap threshold untouched', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();

    $canceled = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::CANCELED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
        'updated_at' => now()->subMinutes(30),
        'manifest' => ['cancelled_by' => 'operator'],
    ]);
    // Force created_at to be old enough to be "stale" if it were QUEUED/RUNNING
    $canceled->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, backup_repository_for($server, $destination));

    expect($reaped)->toBe(0)
        ->and($canceled->fresh()->status)->toBe(BackupStatus::CANCELED)
        ->and($canceled->fresh()->manifest['cancelled_by'])->toBe('operator');
});

it('CANCELED does not block the once-per-day scheduler guard (same treatment as FAILED)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
    ]);

    // A CANCELED run from earlier today — must NOT block today's dispatch
    Backup::factory()->create([
        'server_id' => $plan->server_id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::CANCELED,
        'started_at' => Carbon::create(2026, 9, 11, 3, 0, 0, 'UTC'),
        'completed_at' => Carbon::create(2026, 9, 11, 3, 5, 0, 'UTC'),
    ]);

    // Use the scheduler logic directly (same as CreateBackupJobTest)
    Carbon::setTestNow(Carbon::create(2026, 9, 11, 5, 0, 0, 'UTC'));
    Queue::fake();

    (new CreateBackupJob($user->id))->handle();

    // Should dispatch because CANCELED doesn't block (same as FAILED)
    Queue::assertPushed(RunBackupPlanJob::class, function ($job) use ($plan, $destination) {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });
});
