<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\CreateIntegrityVerificationRunsJob;
use App\Jobs\CreateRestoreTestVerificationRunsJob;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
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
        $job->handle(app(VerificationCadence::class));

        $run = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->first();

        expect($run)->not->toBeNull()
            ->and($run->server_id)->toBe($this->server->id)
            ->and($run->kind)->toBe(VerificationRunKind::INTEGRITY)
            ->and($run->status)->toBe(VerificationRunStatus::QUEUED);
    });

    it('does not create duplicate runs when one is already in-flight (QUEUED)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(1);
    });

    it('does not create duplicate runs when one is already in-flight (RUNNING)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::RUNNING,
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(1);
    });

    it('skips plans with verification_enabled = false', function (): void {
        $this->plan->update(['verification_enabled' => false]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips non-finalized plans', function (): void {
        $this->plan->update(['finalized_at' => null]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips blocked plans', function (): void {
        $this->plan->update(['blocked_reason' => 'Unknown data paths']);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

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
            'completed_at' => now()->subMinutes(480),
        ]);

        $job = new CreateIntegrityVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('kind', VerificationRunKind::INTEGRITY)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(2);
    });
});

describe('CreateRestoreTestVerificationRunsJob', function (): void {
    it('creates exactly one QUEUED restore test run for a due plan', function (): void {
        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $run = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->first();

        expect($run)->not->toBeNull()
            ->and($run->server_id)->toBe($this->server->id)
            ->and($run->kind)->toBe(VerificationRunKind::RESTORE_TEST)
            ->and($run->status)->toBe(VerificationRunStatus::QUEUED);
    });

    it('does not create duplicate runs when one is already in-flight (QUEUED)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(1);
    });

    it('does not create duplicate runs when one is already in-flight (RUNNING)', function (): void {
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::RUNNING,
        ]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(1);
    });

    it('skips plans with verification_enabled = false', function (): void {
        $this->plan->update(['verification_enabled' => false]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips non-finalized plans', function (): void {
        $this->plan->update(['finalized_at' => null]);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->count();

        expect($count)->toBe(0);
    });

    it('skips blocked plans', function (): void {
        $this->plan->update(['blocked_reason' => 'Unknown data paths']);

        $job = new CreateRestoreTestVerificationRunsJob($this->user->id);
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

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
        $job->handle(app(VerificationCadence::class));

        $count = VerificationRun::where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::QUEUED)
            ->count();

        expect($count)->toBe(2);
    });
});
