<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Verification\VerificationRunLifecycle;
use Carbon\Carbon;

/**
 * Tests for VerificationRunLifecycle — the single source of truth for verification
 * run state transitions. These tests drive the lifecycle methods directly (not through
 * the job) to assert the exact status/timestamp/results writes each branch produces.
 */
beforeEach(function (): void {
    $this->lifecycle = app(VerificationRunLifecycle::class);
    $this->audit = app(AuditLogger::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('flips RUNNING to FAILED and writes error into results', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'completed_at' => null,
        'results' => ['some' => 'existing data'],
    ]);

    $exception = new RuntimeException('runner exploded mid-flight');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['error'])->toBe('runner exploded mid-flight')
        ->and($run->results['some'])->toBe('existing data');
});

it('flips QUEUED with started_at to FAILED and writes error into results', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => now()->subMinutes(2),
        'completed_at' => null,
        'results' => [],
    ]);

    $exception = new RuntimeException('adopted but then crashed');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['error'])->toBe('adopted but then crashed');
});

it('flips PASSED to FAILED when calculator throws after runner succeeded', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['score' => 95, 'rto_seconds' => 120],
    ]);

    $exception = new RuntimeException('score calculation threw');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['error'])->toBe('score calculation threw')
        ->and($run->results['score'])->toBe(95)
        ->and($run->results['rto_seconds'])->toBe(120);
});

it('does not mark FAILED when QUEUED with started_at=null (pre-adoption guard throw)', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'results' => null,
    ]);

    $exception = new InvalidArgumentException('already in flight');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::QUEUED)
        ->and($run->started_at)->toBeNull()
        ->and($run->completed_at)->toBeNull();
});

it('keeps existing error tail when already FAILED (no-op)', function (): void {
    $server = Server::factory()->create();

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::FAILED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['error' => 'original failure reason'],
    ]);

    $exception = new RuntimeException('some new unrelated error');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toBe('original failure reason');
});

it('does not clobber reaper-written error when handleFailure runs on a reaped row', function (): void {
    $server = Server::factory()->create();

    // Simulate a row that was already reaped by StaleInFlightVerificationReaper
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::FAILED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['error' => 'orphaned run — process died mid-run; auto-reaped'],
    ]);

    // Now handleFailure is called (e.g., from a late job retry)
    $exception = new RuntimeException('late job error');

    $this->lifecycle->handleFailure($run, $exception, $server, $this->audit);

    $run->refresh();

    // The reaper's error should be preserved, not overwritten
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toBe('orphaned run — process died mid-run; auto-reaped');
});
