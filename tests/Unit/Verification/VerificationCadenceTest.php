<?php

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->cadence = new VerificationCadence;
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

describe('interval resolution', function (): void {
    it('returns config default when plan override is null for integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'verification_integrity_interval_minutes' => null,
        ]);

        expect($this->cadence->integrityIntervalMinutes($plan))
            ->toBe(10080);
    });

    it('returns config default when plan override is null for restore test interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'verification_restore_interval_minutes' => null,
        ]);

        expect($this->cadence->restoreTestIntervalMinutes($plan))
            ->toBe(config('verification.restore_test_interval_minutes', 10080));
    });

    it('returns explicit plan override for integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'verification_integrity_interval_minutes' => 120,
        ]);

        expect($this->cadence->integrityIntervalMinutes($plan))
            ->toBe(120);
    });

    it('returns explicit plan override for restore test interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'verification_restore_interval_minutes' => 2880,
        ]);

        expect($this->cadence->restoreTestIntervalMinutes($plan))
            ->toBe(2880);
    });

    it('calculates staleness window as restore interval times multiplier', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'verification_restore_interval_minutes' => 1440, // 24 hours
        ]);

        expect($this->cadence->stalenessWindowMinutes($plan))
            ->toBe(1440 * config('verification.staleness_multiplier', 2));
    });
});

describe('isDue', function (): void {
    it('returns true for never-run plan', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeTrue();
    });

    it('returns false when verification_enabled is false', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => false,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns false when plan is not finalized', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => null,
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns false when plan is blocked', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => 'Unknown data paths present',
            'verification_enabled' => true,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns false when in-flight QUEUED run exists for same server and kind', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns false when in-flight RUNNING run exists for same server and kind', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::RUNNING,
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns false when completed PASSED run exists within integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_integrity_interval_minutes' => 360, // 6 hours
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subMinutes(180), // 3 hours ago - within 6h window
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns true when completed PASSED run is older than integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_integrity_interval_minutes' => 360, // 6 hours
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subMinutes(480), // 8 hours ago - outside 6h window
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeTrue();
    });

    it('returns false when completed PASSED run exists within restore test interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_restore_interval_minutes' => 10080, // 7 days
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3), // 3 days ago - within 7d window
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::RESTORE_TEST))
            ->toBeFalse();
    });

    it('returns true when completed PASSED restore test run is older than restore test interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_restore_interval_minutes' => 10080, // 7 days
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(10), // 10 days ago - outside 7d window
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::RESTORE_TEST))
            ->toBeTrue();
    });

    it('returns false when completed FAILED run exists within integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_integrity_interval_minutes' => 360,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now()->subMinutes(180),
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeFalse();
    });

    it('returns true when completed FAILED run is older than integrity interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_integrity_interval_minutes' => 360,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now()->subMinutes(480),
        ]);

        expect($this->cadence->isDue($plan, VerificationRunKind::INTEGRITY))
            ->toBeTrue();
    });
});

describe('duePlans', function (): void {
    it('returns only latest finalized unblocked plan per server', function (): void {
        $server2 = Server::factory()->create(['user_id' => $this->user->id]);

        // Server 1: two plans, only latest should be considered
        $oldPlan1 = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDays(2),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);
        $newPlan1 = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        // Server 2: one plan
        $plan2 = BackupPlan::factory()->create([
            'server_id' => $server2->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(2)
            ->and($due->pluck('id')->sort()->values()->all())
            ->toEqual([$newPlan1->id, $plan2->id]);
    });

    it('excludes plans with verification_enabled = false', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => false,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('resolves to empty when newer plan has verification_enabled = false and older has true', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDays(2),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => false,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('excludes non-finalized plans', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => null,
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('excludes blocked plans', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => 'Unknown data paths',
            'verification_enabled' => true,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('excludes servers with in-flight runs', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::QUEUED,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('excludes servers with recent completed runs within interval', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
            'verification_integrity_interval_minutes' => 360,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subMinutes(180),
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(0);
    });

    it('includes servers with no runs ever', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'verification_enabled' => true,
        ]);

        $due = $this->cadence->duePlans(VerificationRunKind::INTEGRITY);

        expect($due)->toHaveCount(1);
    });
});
