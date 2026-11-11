<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\ConnectionException;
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
 *
 * Since task-864, reaping also tears down each reaped run's scratch stack
 * (labeled containers, `stratum-verify-<server>-<run>-` volumes and
 * networks) — an orphaned run dies before StackRestoreTester's `finally`,
 * so without this its stack leaks. The scratch TREE is never touched here:
 * the retention window owns it (ScratchRetentionSweeperTest).
 */
beforeEach(function (): void {
    config([
        'verification.reap_threshold_seconds' => 2,
        'verification.max_run_seconds' => 10,
    ]);

    // The reaper tears the scratch stack down through ServerExecutor. Bind a
    // recording double so the container-resolved reaper below never opens a
    // real SSH session, and so each test can pin the exact teardown
    // commands. Docker listings are canned per test, keyed by the exact
    // listing command.
    $this->executed = [];
    $this->dockerListings = [];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            $this->executed[] = $command;

            return new CommandResult(0, $this->dockerListings[$command] ?? '');
        });
    app()->instance(ServerExecutor::class, $executor);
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

/*
|--------------------------------------------------------------------------
| Scratch stack teardown (task-864)
|--------------------------------------------------------------------------
|
| An orphaned run dies before StackRestoreTester's `finally`
| (`docker compose down -v --remove-orphans`) ever runs, so its labeled
| containers and `stratum-verify-<server>-<run>-` volumes/networks leak.
| The reaper now removes that stack after flipping the rows — best-effort,
| never a reason to fail the reap, and never touching the scratch tree.
|
*/

it('tears down the scratch stack of a stale RUNNING run', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(8),
        'updated_at' => now()->subSeconds(5), // stale heartbeat
        'completed_at' => null,
    ]);

    // Canned docker listings for this run's teardown.
    $this->dockerListings = [
        "docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$run->id}" => "container-a\ncontainer-b",
        "docker volume ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-" => "stratum-verify-{$server->getKey()}-{$run->id}-proj_data",
        "docker network ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-" => 'network-a',
    ];

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(1)
        ->and($run->fresh()->status)->toBe(VerificationRunStatus::FAILED)
        // Each resource is listed first, then removed only because the
        // listing was non-empty.
        ->and($this->executed)->toContain("docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$run->id}")
        ->and($this->executed)->toContain("docker rm -f 'container-a' 'container-b'")
        ->and($this->executed)->toContain("docker volume ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-")
        ->and($this->executed)->toContain("docker volume rm 'stratum-verify-{$server->getKey()}-{$run->id}-proj_data'")
        ->and($this->executed)->toContain("docker network ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-")
        ->and($this->executed)->toContain("docker network rm 'network-a'");
});

it('tears down the scratch stack of a stale QUEUED run', function (): void {
    $server = Server::factory()->create();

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

    // A QUEUED row's job never even started, so nothing ever tore its stack
    // down; the capture must include this arm, not just stale RUNNING rows.
    expect($reaped)->toBe(1)
        ->and($run->fresh()->status)->toBe(VerificationRunStatus::FAILED)
        ->and($this->executed)->toContain("docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$run->id}")
        ->and($this->executed)->toContain("docker volume ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-")
        ->and($this->executed)->toContain("docker network ls -q --filter name=stratum-verify-{$server->getKey()}-{$run->id}-");
});

it('issues no teardown commands for a fresh run', function (): void {
    $server = Server::factory()->create();

    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(30), // old wall-clock age
        'updated_at' => now()->subSeconds(1), // fresh heartbeat — still alive
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    // Nothing was reaped, so nothing was torn down: teardown must key on the
    // reap, never on wall-clock age alone.
    expect($reaped)->toBe(0)
        ->and($this->executed)->toBe([]);
});

it('never removes the scratch tree, which the retention window owns', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(8),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $this->dockerListings = [
        "docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$run->id}" => 'container-a',
    ];

    app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    // Tree removal is RootTree's protocol (`--entrypoint rm` through a root
    // container); the reaper removes the stack only, so a failed run's tree
    // stays inspectable for `restore.scratch_failed_retention_days`.
    $treeRemovals = collect($this->executed)
        ->filter(fn ($c) => str_contains($c, '--entrypoint rm') || str_contains($c, 'rm -rf'))
        ->all();

    expect($treeRemovals)->toBe([]);
});

it('never fails the reap when a teardown command errors', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(8),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    // Every docker command explodes — the reap must still complete and flip
    // the row; cleanup is retried by the next reap or the retention sweeper.
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andThrow(new RuntimeException('docker daemon exploded'));
    app()->instance(ServerExecutor::class, $executor);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    expect($reaped)->toBe(1)
        ->and($run->fresh()->status)->toBe(VerificationRunStatus::FAILED);
});

it('stops the remaining teardown once the host is unreachable', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(8),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    // Each command attempt is recorded, then fails at the connection level:
    // the host is unreachable, so the volume and network listings would
    // only burn fresh connect timeouts against the same dead host.
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            $this->executed[] = $command;

            throw new ConnectionException('host unreachable');
        });
    app()->instance(ServerExecutor::class, $executor);

    $reaped = app(StaleInFlightVerificationReaper::class)
        ->reap($server, VerificationRunKind::RESTORE_TEST);

    // The row is still reaped; only the first teardown command was attempted.
    expect($reaped)->toBe(1)
        ->and($run->fresh()->status)->toBe(VerificationRunStatus::FAILED)
        ->and($this->executed)->toBe([
            "docker ps -aq --filter label=com.stratum.managed=verification --filter label=com.stratum.run={$run->id}",
        ]);
});
