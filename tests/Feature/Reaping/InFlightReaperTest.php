<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Reaping\InFlightReaper;
use Carbon\Carbon;

/**
 * Contract tests for the shared App\Services\Reaping\InFlightReaper (AUD-04-04).
 *
 * The per-domain suites (BackupRunnerTest, StaleInFlightRestoreReaperTest,
 * StaleInFlightVerificationReaperTest) prove each wrapper end to end. This file
 * pins the SHARED seam those wrappers delegate to: the parameterization itself —
 * JSON-merged vs plain-string error fields, per-domain scope isolation, the
 * heartbeat column, the QUEUED/created_at arm, and the reap-threshold fallback —
 * so a future fourth pipeline cannot silently diverge from the contract.
 */
beforeEach(function (): void {
    config([
        'backup.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
        'restore.reap_threshold_seconds' => 2,
        'verification.reap_threshold_seconds' => 2,
        'verification.max_run_seconds' => 10,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('flips a stale RUNNING row to FAILED and writes the note into the domain error field', function (): void {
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
        'manifest' => ['existing' => 'kept'],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5),
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5),
        'results' => ['existing' => 'kept'],
    ]);

    $reaper = app(InFlightReaper::class);

    $reapedBackups = $reaper->reap(
        scope: fn () => Backup::query()
            ->where('server_id', $server->getKey())
            ->where('repository_id', $repository->getKey()),
        runningStatus: BackupStatus::RUNNING,
        queuedStatus: BackupStatus::QUEUED,
        failedStatus: BackupStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'manifest',
        errorFieldHoldsJson: true,
        thresholdKey: 'backup.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
    );

    $reapedRestores = $reaper->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
    );

    $reapedRuns = $reaper->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'verification.reap_threshold_seconds',
        fallbackKey: 'verification.max_run_seconds',
    );

    expect($reapedBackups)->toBe(1)
        ->and($reapedRestores)->toBe(1)
        ->and($reapedRuns)->toBe(1);

    // JSON error field: pre-existing keys are preserved, the note is merged in.
    // completed_at carries the row's ORIGINAL start time (not the reap moment)
    // so cadence windows read reaped rows truthfully.
    $backup->refresh();
    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($backup->manifest)->toBe([
            'existing' => 'kept',
            'error' => 'orphaned run — process died mid-run; auto-reaped',
        ]);

    // Plain string error field.
    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($restore->error)->toBe('orphaned run — process died mid-run; auto-reaped');

    $run->refresh();
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at->getTimestamp())->toBe($startedAt->getTimestamp())
        ->and($run->results)->toBe([
            'existing' => 'kept',
            'error' => 'orphaned run — process died mid-run; auto-reaped',
        ]);
});

it('leaves a young RUNNING row and a terminal row alone, and returns the running count', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create();
    $repository = BackupRepository::factory()->create(['backup_destination_id' => $destination->id, 'server_id' => $server->id]);

    $young = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'updated_at' => now(), // fresh heartbeat
    ]);

    $terminal = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'updated_at' => now()->subSeconds(5),
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Backup::query()
            ->where('server_id', $server->getKey())
            ->where('repository_id', $repository->getKey()),
        runningStatus: BackupStatus::RUNNING,
        queuedStatus: BackupStatus::QUEUED,
        failedStatus: BackupStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'manifest',
        errorFieldHoldsJson: true,
        thresholdKey: 'backup.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
    );

    expect($reaped)->toBe(0)
        ->and($young->fresh()->status)->toBe(BackupStatus::RUNNING)
        ->and($terminal->fresh()->status)->toBe(BackupStatus::COMPLETED);
});

it('reaps a stale QUEUED row on created_at even when its heartbeat is fresh', function (): void {
    $server = Server::factory()->create();

    $staleQueued = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'updated_at' => now(), // fresh, but IGNORED for the QUEUED arm
    ]);
    $queuedAt = now()->subSeconds(5);
    $staleQueued->forceFill(['created_at' => $queuedAt])->saveQuietly();

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
    );

    expect($reaped)->toBe(1)
        ->and($staleQueued->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($staleQueued->fresh()->completed_at->getTimestamp())->toBe($queuedAt->getTimestamp())
        ->and($staleQueued->fresh()->error)->toBe('queued run never picked up — reaped');
});

it('keys staleness on the supplied heartbeat column, not started_at', function (): void {
    $server = Server::factory()->create();

    // Old wall-clock age, fresh heartbeat: keying on started_at would reap it.
    $live = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subSeconds(60),
        'updated_at' => now()->subSeconds(1),
        'completed_at' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::INTEGRITY),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'verification.reap_threshold_seconds',
        fallbackKey: 'verification.max_run_seconds',
    );

    expect($reaped)->toBe(0)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('follows the fallback budget only when the reap threshold key is unset', function (): void {
    config(['verification.reap_threshold_seconds' => null]);

    $server = Server::factory()->create();

    $live = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $reap = fn (): int => app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'verification.reap_threshold_seconds',
        fallbackKey: 'verification.max_run_seconds',
    );

    // 5s old, 10s fallback budget → not stale yet.
    expect($reap())->toBe(0)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::RUNNING);

    Carbon::setTestNow(now()->addSeconds(6));

    expect($reap())->toBe(1)
        ->and($live->fresh()->status)->toBe(VerificationRunStatus::FAILED);
});

it('falls back to updated_at for completed_at when a RUNNING row has no started_at', function (): void {
    $server = Server::factory()->create();

    // A legacy RUNNING row can have a null started_at; the reap timestamp must
    // still be the row's own last-known time (the updated_at heartbeat), never
    // now() — a reaped tombstone must not sit inside the cadence's fresh window.
    $heartbeat = now()->subSeconds(5);

    $orphan = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => null,
        'updated_at' => $heartbeat, // stale heartbeat
        'completed_at' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'verification.reap_threshold_seconds',
        fallbackKey: 'verification.max_run_seconds',
    );

    $orphan->refresh();

    expect($reaped)->toBe(1)
        ->and($orphan->status)->toBe(VerificationRunStatus::FAILED)
        ->and($orphan->completed_at->getTimestamp())->toBe($heartbeat->getTimestamp());
});

it('reaps an untouched QUEUED row past the threshold when keying staleness on updated_at', function (): void {
    $server = Server::factory()->create();

    $untouched = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $queuedAt = now()->subSeconds(5);
    $untouched->forceFill(['created_at' => $queuedAt, 'updated_at' => $queuedAt])->saveQuietly();

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
        queuedColumn: 'updated_at',
    );

    expect($reaped)->toBe(1)
        ->and($untouched->fresh()->status)->toBe(RestoreStatus::FAILED);
});

it('leaves a touched QUEUED row alone when keying staleness on updated_at', function (): void {
    $server = Server::factory()->create();

    $touched = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $touched->forceFill(['created_at' => now()->subSeconds(5)])->saveQuietly();
    $touched->touch(); // updated_at = now (liveness heartbeat)

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
        queuedColumn: 'updated_at',
    );

    expect($reaped)->toBe(0)
        ->and($touched->fresh()->status)->toBe(RestoreStatus::QUEUED);
});

it('defaults the queued column to created_at so existing callers are pinned', function (): void {
    $server = Server::factory()->create();

    $row = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'updated_at' => now(), // fresh heartbeat, ignored by default
    ]);
    $row->forceFill(['created_at' => now()->subSeconds(5)])->saveQuietly();

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
        // queuedColumn omitted → defaults to created_at
    );

    expect($reaped)->toBe(1)
        ->and($row->fresh()->status)->toBe(RestoreStatus::FAILED);
});

it('does not let extraAttributes override engine-owned keys', function (): void {
    $server = Server::factory()->create();

    $startedAt = now()->subSeconds(5);

    $sentinel = Carbon::parse('2020-01-01 00:00:00');

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5),
        'error' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => Restore::query()->executingOn($server),
        runningStatus: RestoreStatus::RUNNING,
        queuedStatus: RestoreStatus::QUEUED,
        failedStatus: RestoreStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'error',
        errorFieldHoldsJson: false,
        thresholdKey: 'restore.reap_threshold_seconds',
        fallbackKey: 'backup.max_run_seconds',
        extraAttributes: [
            'status' => RestoreStatus::COMPLETED,
            'error' => 'override',
            'completed_at' => $sentinel,
        ],
    );

    $restore->refresh();

    expect($reaped)->toBe(1)
        ->and($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->toBe('orphaned run — process died mid-run; auto-reaped')
        ->and($restore->completed_at->getTimestamp())->toBe($startedAt->getTimestamp());
});

it('null-safes the omitted fallbackKey arm when the threshold key exists-with-null', function (): void {
    config()->set('reaping.test_threshold_seconds', null);

    $server = Server::factory()->create();

    $row = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'reaping.test_threshold_seconds',
    );

    expect($reaped)->toBe(0)
        ->and($row->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('null-safes the explicit fallbackKey arm when the fallback key exists-with-null', function (): void {
    config()->set('reaping.test_threshold_seconds', null);
    config()->set('reaping.test_fallback_seconds', null);

    $server = Server::factory()->create();

    $row = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'reaping.test_threshold_seconds',
        fallbackKey: 'reaping.test_fallback_seconds',
    );

    expect($reaped)->toBe(0)
        ->and($row->fresh()->status)->toBe(VerificationRunStatus::RUNNING);
});

it('reaps a 5s-stale row when fallbackDefault is 3 and the threshold key is absent', function (): void {
    $server = Server::factory()->create();

    $row = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $reaped = app(InFlightReaper::class)->reap(
        scope: fn () => VerificationRun::query()
            ->where('server_id', $server->getKey())
            ->where('kind', VerificationRunKind::RESTORE_TEST),
        runningStatus: VerificationRunStatus::RUNNING,
        queuedStatus: VerificationRunStatus::QUEUED,
        failedStatus: VerificationRunStatus::FAILED,
        heartbeatColumn: 'updated_at',
        errorField: 'results',
        errorFieldHoldsJson: true,
        thresholdKey: 'reaping.absent_threshold_seconds',
        fallbackDefault: 3,
    );

    expect($reaped)->toBe(1)
        ->and($row->fresh()->status)->toBe(VerificationRunStatus::FAILED);
});
