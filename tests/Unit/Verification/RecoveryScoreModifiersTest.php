<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->cadence = new VerificationCadence;
    $this->calculator = new RecoveryScoreCalculator($this->cadence);
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

describe('staleness cap', function (): void {
    it('caps total at 50 when restore test has never passed', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->staleness_capped)->toBeTrue()
            ->and($score->total)->toBeLessThanOrEqual(50);
    });

    it('caps total at 50 when passed restore test is older than 2× interval', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(15),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->staleness_capped)->toBeTrue()
            ->and($score->total)->toBeLessThanOrEqual(50);
    });

    it('does not cap total when passed restore test is within 2× window', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(5),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->staleness_capped)->toBeFalse();
    });
});

describe('unknown-data penalty', function (): void {
    it('applies 0 penalty when unknown percentage is below 5%', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 1_000_000_000,
            'total_size_bytes' => 100_000_000_000,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->unknown_data_penalty)->toBe(0);
    });

    it('applies 1 penalty when unknown percentage is 5-9.99%', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 5_000_000_000,
            'total_size_bytes' => 100_000_000_000,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->unknown_data_penalty)->toBe(1);
    });

    it('applies 15 penalty when unknown percentage is 75% or higher', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 75_000_000_000,
            'total_size_bytes' => 100_000_000_000,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->unknown_data_penalty)->toBe(15);
    });
});

describe('cap applied before penalty', function (): void {
    it('applies cap first then penalty (worked example right card)', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 62_400_000_000,
            'total_size_bytes' => 130_000_000_000,
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
        ]);
        $persistentStorage = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'host_path' => '/srv/persistent',
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $persistentClassification->id,
            'storage_item_id' => $persistentStorage->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        $derivedClassification = Classification::factory()->create([
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        // Add snapshot_paths to manifest with staging dir and persistent path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [$stagingDir, '/srv/persistent']]
            ),
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(20),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->staleness_capped)->toBeTrue()
            ->and($score->unknown_data_penalty)->toBe(9)
            ->and($score->total)->toBe(41);
    });

    it('applies cap then penalty with sum 100, never ran, 50% unknown', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 50_000_000_000,
            'total_size_bytes' => 100_000_000_000,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(20),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->staleness_capped)->toBeTrue()
            ->and($score->unknown_data_penalty)->toBe(10)
            ->and($score->total)->toBe(40);
    });
});

describe('persistence of modifier fields', function (): void {
    it('persists staleness_capped and unknown_data_penalty in RecoveryScore', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 10_000_000_000,
            'total_size_bytes' => 100_000_000_000,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']]],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score)->toBeInstanceOf(RecoveryScore::class)
            ->and($score->staleness_capped)->toBeFalse()
            ->and($score->unknown_data_penalty)->toBe(2)
            ->and($score->total)->toBeLessThanOrEqual(100);
    });
});
