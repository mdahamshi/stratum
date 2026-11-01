<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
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

it('force-fails a RUNNING row whose updated_at is older than the threshold', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);

    $startedAt = now()->subSeconds(5);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5), // stale heartbeat
        'completed_at' => null,
        'manifest' => ['existing' => 'kept'],
    ]);

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, $repository);

    $backup->refresh();

    expect($reaped)->toBe(1)
        ->and($backup->status)->toBe(BackupStatus::FAILED)
        // Reaped rows carry their ORIGINAL start time, not the reap moment,
        // so cadence windows and displays read them truthfully.
        ->and($backup->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($backup->manifest)->toBe([
            'existing' => 'kept',
            'error' => 'orphaned run — process died mid-poll; auto-reaped',
        ]);
});

it('force-fails a QUEUED row whose created_at is older than the threshold', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);

    // A QUEUED row is never adopted, so it has NO started_at — its age must be
    // read off created_at. Filtering on started_at would silently match nothing
    // and the row would strand the server/destination pair forever.
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $backup->forceFill(['created_at' => now()->subSeconds(5)])->saveQuietly();

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, $repository);

    $backup->refresh();

    expect($reaped)->toBe(1)
        ->and($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->completed_at->getTimestamp())->toBe($backup->created_at->getTimestamp())
        ->and($backup->manifest['error'])->toBe('queued run never picked up — reaped');
});

it('leaves a backup inside the threshold alone', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);

    $running = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
        'updated_at' => now(), // fresh heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, $repository);

    expect($reaped)->toBe(0)
        ->and($running->fresh()->status)->toBe(BackupStatus::RUNNING);
});

it('never touches another server, another destination, or a terminal row', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);
    $otherServer = Server::factory()->create();
    $otherDestination = BackupDestination::factory()->create();
    $otherRepository = BackupRepository::factory()->create(['backup_destination_id' => $otherDestination->id, 'server_id' => $otherServer->id]);

    $staleForSomeoneElse = Backup::factory()->create([
        'server_id' => $otherServer->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $staleOtherDestination = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $otherRepository->id,
        'status' => BackupStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $alreadyTerminal = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'updated_at' => now()->subSeconds(5),
    ]);

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, $repository);

    expect($reaped)->toBe(0)
        ->and($staleForSomeoneElse->fresh()->status)->toBe(BackupStatus::RUNNING)
        ->and($staleOtherDestination->fresh()->status)->toBe(BackupStatus::RUNNING)
        ->and($alreadyTerminal->fresh()->status)->toBe(BackupStatus::COMPLETED);
});

it('follows backup.max_run_seconds only when reap_threshold_seconds is unset', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);

    // The key EXISTS with a null value when the env var is absent, so the read
    // must be `config(key) ?? config(other)`. A two-argument
    // config('backup.reap_threshold_seconds', N) read yields null here,
    // which Carbon coerces to 0 — collapsing the threshold to now() and reaping
    // every in-flight row, a live run's own included.
    config(['backup.reap_threshold_seconds' => null]);

    $live = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    // 5s old, 10s budget → not stale yet.
    expect(app(StaleInFlightBackupReaper::class)->reap($server, $repository))->toBe(0)
        ->and($live->fresh()->status)->toBe(BackupStatus::RUNNING);

    // Past the 10s budget → stale, proving the fallback is read at all.
    Carbon::setTestNow(now()->addSeconds(6));

    $reaped = app(StaleInFlightBackupReaper::class)->reap($server, $repository);

    expect($reaped)->toBe(1)
        ->and($live->fresh()->status)->toBe(BackupStatus::FAILED);
});
