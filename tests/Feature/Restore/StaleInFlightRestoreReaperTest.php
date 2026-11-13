<?php

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'restore.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('force-fails a RUNNING row whose updated_at is older than the threshold', function (): void {
    $server = Server::factory()->create();

    $startedAt = now()->subSeconds(5);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5), // stale heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    $restore->refresh();

    expect($reaped)->toBe(1)
        ->and($restore->status)->toBe(RestoreStatus::FAILED)
        // Reaped rows carry their ORIGINAL start time, not the reap moment.
        ->and($restore->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($restore->error)->toBe('orphaned run — process died mid-run; auto-reaped');
});

it('force-fails a QUEUED row whose heartbeat is older than the threshold', function (): void {
    $server = Server::factory()->create();

    // A QUEUED row is never adopted, so it has NO started_at — its age must be
    // read off the liveness column. Filtering on started_at would silently match
    // nothing and the row would strand the server forever.
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $restore->forceFill(['created_at' => now()->subSeconds(5), 'updated_at' => now()->subSeconds(5)])->saveQuietly();

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    $restore->refresh();

    expect($reaped)->toBe(1)
        ->and($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->completed_at->getTimestamp())->toBe($restore->created_at->getTimestamp())
        ->and($restore->error)->toBe('queued run never picked up — reaped');
});

it('leaves a restore inside the threshold alone', function (): void {
    $server = Server::factory()->create();

    $running = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now(),
        'updated_at' => now(), // fresh heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    expect($reaped)->toBe(0)
        ->and($running->fresh()->status)->toBe(RestoreStatus::RUNNING);
});

it('never touches another server or a terminal row', function (): void {
    $server = Server::factory()->create();
    $otherServer = Server::factory()->create();

    $staleForSomeoneElse = Restore::factory()->create([
        'server_id' => $otherServer->id,
        'status' => RestoreStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $alreadyTerminal = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'updated_at' => now()->subSeconds(5),
    ]);

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    expect($reaped)->toBe(0)
        ->and($staleForSomeoneElse->fresh()->status)->toBe(RestoreStatus::RUNNING)
        ->and($alreadyTerminal->fresh()->status)->toBe(RestoreStatus::COMPLETED);
});

it('follows backup.max_run_seconds only when reap_threshold_seconds is unset', function (): void {
    $server = Server::factory()->create();

    // The key EXISTS with a null value when the env var is absent, so the read
    // must be `config(key) ?? config(other)`. A two-argument
    // config('restore.reap_threshold_seconds', N) read yields null here,
    // which Carbon coerces to 0 — collapsing the threshold to now() and reaping
    // every in-flight row, a live run's own included.
    config(['restore.reap_threshold_seconds' => null]);

    $live = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    // 5s old, 10s budget → not stale yet.
    expect(app(StaleInFlightRestoreReaper::class)->reap($server))->toBe(0)
        ->and($live->fresh()->status)->toBe(RestoreStatus::RUNNING);

    // Past the 10s budget → stale, proving the fallback is read at all.
    Carbon::setTestNow(now()->addSeconds(6));

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    expect($reaped)->toBe(1)
        ->and($live->fresh()->status)->toBe(RestoreStatus::FAILED);
});

it('scopes to executingOn which covers both target_server_id and null-target', function (): void {
    $sourceServer = Server::factory()->create();
    $targetServer = Server::factory()->create();

    // null-target restore on source server
    $nullTargetRestore = Restore::factory()->create([
        'server_id' => $sourceServer->id,
        'target_server_id' => null,
        'status' => RestoreStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
    ]);

    // set-target restore on target server
    $setTargetRestore = Restore::factory()->create([
        'server_id' => $sourceServer->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
    ]);

    // Reap for source server - should reap null-target
    $reapedSource = app(StaleInFlightRestoreReaper::class)->reap($sourceServer);
    $nullTargetRestore->refresh();
    $setTargetRestore->refresh();

    expect($reapedSource)->toBe(1)
        ->and($nullTargetRestore->status)->toBe(RestoreStatus::FAILED)
        ->and($setTargetRestore->status)->toBe(RestoreStatus::RUNNING);

    // Reap for target server - should reap set-target
    $reapedTarget = app(StaleInFlightRestoreReaper::class)->reap($targetServer);
    $setTargetRestore->refresh();

    expect($reapedTarget)->toBe(1)
        ->and($setTargetRestore->status)->toBe(RestoreStatus::FAILED);
});
