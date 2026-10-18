<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\CreateIntegrityVerificationRunsJob;
use App\Jobs\CreateRestoreTestVerificationRunsJob;
use App\Jobs\RunVerificationJob;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\StaleInFlightVerificationReaper;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // These jobs dispatch RunVerificationJob onto the `redis-long` connection.
    // Without the fake, phpunit's QUEUE_CONNECTION=sync is overridden by the job's
    // own connection and the dispatch silently lands on the developer's real
    // Redis `verification` queue — pushed, never consumed, and invisible to these
    // assertions.
    Queue::fake();

    config([
        'verification.reap_threshold_seconds' => 2,
        'verification.max_run_seconds' => 10,
    ]);

    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'verification_enabled' => true,
    ]);
});

describe('CreateIntegrityVerificationRunsJob', function (): void {
    it('creates exactly one QUEUED integrity run for a due plan', function (): void {
        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $run = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->first();

        expect($run)->not->toBeNull()
            ->and($run->server_id)->toBe($this->server->id)
            ->and($run->kind)->toBe(VerificationRunKind::INTEGRITY)
            ->and($run->status)->toBe(VerificationRunStatus::QUEUED);

        // Create-QUEUED-before-dispatch (docs/adr/0001): the row exists BEFORE the
        // dispatch and the handed-over id is that same row, so a job lost in the
        // gap still leaves the run visible in history instead of silently never
        // having happened.
        Queue::assertPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->verificationRunId === $run->id);
    });

    it('does not create duplicate runs when one is already in-flight (QUEUED)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(1);
    });

    it('does not create duplicate runs when one is already in-flight (RUNNING)', function (): void {
        // Fresh heartbeat: the factory default (started_at = 5 minutes ago) is
        // STALE under this file's 2s reap threshold, so the pre-gate reaper
        // would correctly force-fail it and admit a re-dispatch.
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now(),
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(1);
    });

    it('skips plans with verification_enabled = false', function (): void {
        $this->plan->update(['verification_enabled' => false]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips non-finalized plans', function (): void {
        $this->plan->update(['finalized_at' => null]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips blocked plans', function (): void {
        $this->plan->update(['blocked_reason' => 'Unknown data paths']);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips plans with recent completed integrity run within interval', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subMinutes(180),
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(0);
    });

    it('creates run when completed integrity run is older than interval', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subMinutes(10081),
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(1);
    });

    it('only processes plans belonging to the specified user', function (): void {
        $otherUser = User::factory()->create();
        $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
        BackupPlan::factory()->create([
            'server_id' => $otherServer->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(1);
        expect(VerificationRun::where('server_id', $otherServer->id)->count())->toBe(0);
    });

    it('processes all users when no userId is specified', function (): void {
        $otherUser = User::factory()->create();
        $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
        BackupPlan::factory()->create([
            'server_id' => $otherServer->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $job = new CreateIntegrityVerificationRunsJob(null);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(2);
    });
});

describe('CreateRestoreTestVerificationRunsJob', function (): void {
    it('creates exactly one QUEUED restore test run for a due plan', function (): void {
        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $run = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->first();

        expect($run)->not->toBeNull()
            ->and($run->server_id)->toBe($this->server->id)
            ->and($run->kind)->toBe(VerificationRunKind::RESTORE_TEST)
            ->and($run->status)->toBe(VerificationRunStatus::QUEUED);

        Queue::assertPushed(RunVerificationJob::class, fn (RunVerificationJob $job): bool => $job->verificationRunId === $run->id);
    });

    it('does not create duplicate runs when one is already in-flight (QUEUED)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(1);
    });

    it('does not create duplicate runs when one is already in-flight (RUNNING)', function (): void {
        // Fresh heartbeat: the factory default (started_at = 5 minutes ago) is
        // STALE under this file's 2s reap threshold, so the pre-gate reaper
        // would correctly force-fail it and admit a re-dispatch.
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now(),
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(1);
    });

    it('skips plans with verification_enabled = false', function (): void {
        $this->plan->update(['verification_enabled' => false]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips non-finalized plans', function (): void {
        $this->plan->update(['finalized_at' => null]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips blocked plans', function (): void {
        $this->plan->update(['blocked_reason' => 'Unknown data paths']);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips plans with recent completed restore test run within interval', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(0);
    });

    it('creates run when completed restore test run is older than interval', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(10),
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(1);
    });

    it('only processes plans belonging to the specified user', function (): void {
        $otherUser = User::factory()->create();
        $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
        BackupPlan::factory()->create([
            'server_id' => $otherServer->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(1);
        expect(VerificationRun::where('server_id', $otherServer->id)->count())->toBe(0);
    });

    it('processes all users when no userId is specified', function (): void {
        $otherUser = User::factory()->create();
        $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
        BackupPlan::factory()->create([
            'server_id' => $otherServer->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob(null);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        $count = VerificationRun::where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(2);
    });

    it('reaps a stranded row before the cadence gate, so a lost job cannot self-block the cadence forever', function (): void {
        // The P1-2 failure mode, isolated: a row whose dispatched job was lost.
        // `isDue()` refuses while any QUEUED/RUNNING row exists for the
        // (server, kind) pair, and that refusal happens out here — so without a
        // reap at this gate the server never gets another tick, ever.
        // Set a short restore test interval so the reaped row's original created_at
        // (3 hours ago) falls outside the window, proving the cadence unblocks.
        $this->plan->update(['verification_restore_interval_minutes' => 60]);

        $stranded = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
        ]);
        $stranded->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        expect($stranded->fresh()->status)->toBe(VerificationRunStatus::FAILED)
            ->and(Queue::pushed(RunVerificationJob::class))->toHaveCount(1);
    });

    it('keeps a fresh in-flight row blocking the cadence', function (): void {
        $inFlight = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class), app(StaleInFlightVerificationReaper::class));

        expect($inFlight->fresh()->status)->toBe(VerificationRunStatus::QUEUED)
            ->and(Queue::pushed(RunVerificationJob::class))->toBeEmpty();
    });
});
