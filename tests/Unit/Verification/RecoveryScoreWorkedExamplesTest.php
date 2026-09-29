<?php

use App\Enums\BackupStatus;
use App\Enums\Policy;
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

describe('§5 worked example — LEFT card (94/100)', function (): void {
    it('matches the documented 94/100 outcome', function (): void {
        // Server with DB detected, no Proxmox
        // Applicable components: backup 20 PASS, db 20 PASS, persistent 20 PASS,
        // derived-excluded 10 PASS, verified 20 PASS; restore-safety N/A folds its 10 into
        // verified ⇒ max 100, earned 100.
        // Latest PASSED RESTORE_TEST VerificationRun 3 days ago vs 7-day interval ⇒ not
        // stale, not capped (staleness_capped false).
        // total_storage 200 GB, unknown 64 GB ⇒ 32% ⇒ penalty floor(32/5) = 6 ⇒ 100 − 6 = 94.

        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080, // 7 days
            'unknown_size_bytes' => 64_000_000_000, // 64 GB
            'total_size_bytes' => 200_000_000_000, // 200 GB
        ]);

        // Persistent volumes - all REQUIRED and included
        $persistentClassification = Classification::factory()->persistent()->create();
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

        // Derived data - excluded
        $derivedClassification = Classification::factory()->derived()->create();
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        // Backup completed
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
            ],
        ]);

        // Add snapshot_paths to manifest with staging dir and persistent path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [$stagingDir, '/srv/persistent']]
            ),
        ]);

        // Verified restore test PASSED 3 days ago (within 2×7=14 day window)
        $restoreTest = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score)->toBeInstanceOf(RecoveryScore::class)
            ->and($score->backup_completed_score)->toBe(20)
            ->and($score->db_dump_integrity_score)->toBe(20)
            ->and($score->persistent_volumes_score)->toBe(20)
            ->and($score->derived_excluded_score)->toBe(10)
            ->and($score->restore_safety_score)->toBeNull() // N/A, no Proxmox
            ->and($score->verified_restore_score)->toBe(30) // 20 + folded 10 (restore-safety)
            ->and($score->staleness_capped)->toBeFalse()
            ->and($score->unknown_data_penalty)->toBe(6)
            ->and($score->total)->toBe(94)
            ->and($score->verification_run_id)->toBe($restoreTest->id);
    });
});

describe('§5 worked example — RIGHT card (41/100)', function (): void {
    it('matches the documented 41/100 outcome with staleness_capped true', function (): void {
        // Server with DB detected, no Proxmox.
        // Components: backup 20 PASS, db 0 FAIL, persistent 20 PASS, derived-excluded 10 PASS,
        // verified 0 (restore never tested); restore-safety N/A folds its 10 into verified.
        // Component sum 50 ⇒ staleness cap min(components, 50) = 50, with staleness_capped true.
        // total_storage 130 GB, unknown 62 GB ⇒ 47.69% ⇒ penalty floor(47.69/5) = 9 ⇒ 50 − 9 = 41.

        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080, // 7 days
            'unknown_size_bytes' => 62_000_000_000, // 62 GB
            'total_size_bytes' => 130_000_000_000, // 130 GB
        ]);

        // Persistent volumes - all REQUIRED and included
        $persistentClassification = Classification::factory()->persistent()->create();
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

        // Derived data - excluded
        $derivedClassification = Classification::factory()->derived()->create();
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        // Backup completed but DB dump FAILED
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'failed']],
            ],
        ]);

        // Add snapshot_paths to manifest with staging dir and persistent path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [$stagingDir, '/srv/persistent']]
            ),
        ]);

        // No PASSED restore test ever (verified = 0)
        // No VerificationRun for RESTORE_TEST at all

        $score = $this->calculator->calculate($this->server);

        expect($score)->toBeInstanceOf(RecoveryScore::class)
            ->and($score->backup_completed_score)->toBe(20)
            ->and($score->db_dump_integrity_score)->toBe(0) // FAIL
            ->and($score->persistent_volumes_score)->toBe(20)
            ->and($score->derived_excluded_score)->toBe(10)
            ->and($score->restore_safety_score)->toBeNull() // N/A, no Proxmox
            ->and($score->verified_restore_score)->toBe(0) // never tested
            ->and($score->staleness_capped)->toBeTrue()
            ->and($score->unknown_data_penalty)->toBe(9)
            ->and($score->total)->toBe(41)
            ->and($score->verification_run_id)->toBeNull();
    });
});
