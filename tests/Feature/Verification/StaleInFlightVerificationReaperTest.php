<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Verification\StaleInFlightVerificationReaper;
use Carbon\Carbon;

/**
 * Tests for StaleInFlightVerificationReaper — the verification-domain port of
 * StaleInFlightBackupReaper (docs/adr/0001), now a thin wrapper over the shared
 * App\Services\Reaping\InFlightReaper (AUD-04-04).
 *
 * The stranding argument is the whole reason it exists: a row whose dispatched
 * job was lost stays QUEUED/RUNNING forever, and `VerificationCadence::isDue()`
 * refuses while any such row exists — so one lost job silently disables
 * verification for that server for good.
 *
 * The RUNNING arm keys on the `updated_at` heartbeat, matching backup and
 * restore (AUD-04-04): an old `started_at` with a fresh `updated_at` must
 * SURVIVE, because a live multi-hour run keeps its heartbeat fresh while its
 * start time is fixed.
 *
 * Time is pinned with Carbon::setTestNow, and the reap threshold is straddle-set
 * (threshold 2s, fallback budget 10s, stale row 5s) so these tests fail if
 * either knob drifts onto the other's consumer.
 */
beforeEach(function (): void {
    config([
        'verification.reap_threshold_seconds' => 2,
        'verification.max_run_seconds' => 10,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('force-fails a RUNNING row whose updated_at heartbeat is older than the threshold', function (): void {
    $server = Server::factory()->create();

    // started_at and updated_at deliberately DIFFER: completed_at must come
    // from started_at (the original start), not the heartbeat, and not now().
    $startedAt = now()->subSeconds(8);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5), // stale heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    $run->refresh();

    expect($reaped)->toBe(1)
        ->and($run->status)->toBe(VerificationRunStatus::FAILED)
        // Reaped rows carry their ORIGINAL start time so cadence windows and
        // displays read them truthfully — never the reap moment.
        ->and($run->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($run->results['error'])->toBe('orphaned run — process died mid-run; auto-reaped');
});

it('does not reap a RUNNING row whose updated_at heartbeat is fresh even though started_at is old', function (): void {
    // AUD-04-04: the verification RUNNING arm must key on the updated_at
    // heartbeat, not started_at. Before the consolidation it keyed on
    // started_at, so this still-live row (started 30s ago, heartbeat 1s ago)
    // was force-failed as though its process had died.
    $server = Server::factory()->create();

    $live = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(30), // old wall-clock age
        'updated_at' => now()->subSeconds(1),  // fresh heartbeat — still alive
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(0)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('force-fails a QUEUED row whose created_at is older than the threshold', function (): void {
    $server = Server::factory()->create();

    // A QUEUED row is never adopted, so it has NO started_at — its age must be
    // read off created_at. Filtering on started_at would silently match nothing
    // and the row would strand the server forever.
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $run->forceFill(['created_at' => now()->subSeconds(5)])->saveQuietly();

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    $run->refresh();

    expect($reaped)->toBe(1)
        ->and($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at->getTimestamp())->toBe($run->created_at->getTimestamp())
        ->and($run->results['error'])->toBe('queued run never picked up — reaped');
});

it('leaves a run inside the threshold alone', function (): void {
    $server = Server::factory()->create();

    $running = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
        'updated_at' => now(), // fresh heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(0)
        ->and($running->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('never touches another server, another kind, or a terminal row', function (): void {
    $server = Server::factory()->create();
    $otherServer = Server::factory()->create();

    $staleForSomeoneElse = VerificationRun::factory()->create([
        'server_id' => $otherServer->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $staleOtherKind = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $alreadyTerminal = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
    ]);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(0)
        ->and($staleForSomeoneElse->fresh()->status)->toBe(VerificationRunStatus::RUNNING)
        ->and($staleOtherKind->fresh()->status)->toBe(VerificationRunStatus::RUNNING)
        ->and($alreadyTerminal->fresh()->status)->toBe(VerificationRunStatus::PASSED);
});

it('follows max_run_seconds only when reap_threshold_seconds is unset', function (): void {
    $server = Server::factory()->create();

    // The key EXISTS with a null value when the env var is absent, so the read
    // must be `config(key) ?? config(other)`. A two-argument
    // config('verification.reap_threshold_seconds', N) read yields null here,
    // which Carbon coerces to 0 — collapsing the threshold to now() and reaping
    // every in-flight row, a live run's own included.
    config(['verification.reap_threshold_seconds' => null]);

    $live = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    // 5s old, 10s budget → not stale yet.
    expect(app(StaleInFlightVerificationReaper::class)->reap($server, VerificationRunKind::RESTORE_TEST))->toBe(0)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::RUNNING);

    // Past the 10s budget → stale, proving the fallback is read at all.
    Carbon::setTestNow(now()->addSeconds(6));

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(1)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::FAILED);
});
