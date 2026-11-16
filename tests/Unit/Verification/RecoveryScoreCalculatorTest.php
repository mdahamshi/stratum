<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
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

describe('backupCompletedScore', function (): void {
    it('returns 20 when latest backup is COMPLETED', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
        ]);

        expect($this->calculator->backupCompletedScore($this->server))->toBe(20);
    });

    it('returns 0 when no completed backup exists', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::FAILED,
            'completed_at' => now(),
        ]);

        expect($this->calculator->backupCompletedScore($this->server))->toBe(0);
    });

    it('returns 0 when no backup exists at all', function (): void {
        expect($this->calculator->backupCompletedScore($this->server))->toBe(0);
    });

    it('uses the latest completed backup', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subDay(),
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::FAILED,
            'completed_at' => now(),
        ]);

        expect($this->calculator->backupCompletedScore($this->server))->toBe(20);
    });
});

describe('dbDumpIntegrityScore', function (): void {
    it('returns null when no completed backup exists', function (): void {
        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBeNull();
    });

    it('returns null when backup has no db_dumps in manifest', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['included' => 1],
        ]);

        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBeNull();
    });

    it('returns null when db_dumps array is empty', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['db_dumps' => []],
        ]);

        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBeNull();
    });

    it('returns 20 when all db_dumps have status ok', function (): void {
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [
                    ['engine' => 'postgresql', 'status' => 'ok'],
                    ['engine' => 'mysql', 'status' => 'ok'],
                ],
                'snapshot_paths' => [],
            ],
        ]);

        // Update manifest to include the staging directory path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [$stagingDir]]
            ),
        ]);

        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBe(20);
    });

    it('returns 0 when any db_dump has status failed', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [
                    ['engine' => 'postgresql', 'status' => 'ok'],
                    ['engine' => 'mysql', 'status' => 'failed'],
                ],
            ],
        ]);

        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBe(0);
    });

    it('returns 0 when any db_dump has status skipped', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [
                    ['engine' => 'postgresql', 'status' => 'ok'],
                    ['engine' => 'mysql', 'status' => 'skipped'],
                ],
            ],
        ]);

        expect($this->calculator->dbDumpIntegrityScore($this->server))->toBe(0);
    });
});

describe('persistentVolumesScore', function (): void {
    it('returns 0 when no finalized plan exists', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => null,
            'blocked_reason' => null,
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(0);
    });

    it('returns 0 when plan is blocked', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => 'Unknown data paths',
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(0);
    });

    it('returns 0 when no completed backup exists', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(0);
    });

    it('returns 20 when no persistent REQUIRED items exist', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        // Only derived items
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => Classification::factory()->create(['data_nature' => DataNature::DERIVED]),
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(20);
    });

    it('returns 20 when all persistent REQUIRED items are present in snapshot', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(20);
    });

    it('returns 0 when any persistent REQUIRED item is absent from snapshot', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        // Snapshot paths missing the required path
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/other/path']],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(0);
    });

    it('uses the latest finalized unblocked plan', function (): void {
        $oldPlan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDays(2),
            'blocked_reason' => null,
        ]);
        $classification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        BackupPlanItem::factory()->create([
            'plan_id' => $oldPlan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::REQUIRED,
            'included' => false,
        ]);

        $newPlan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $newPlan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        expect($this->calculator->persistentVolumesScore($this->server))->toBe(20);
    });
});

describe('derivedExcludedScore', function (): void {
    it('returns 0 when no finalized plan exists', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => null,
            'blocked_reason' => null,
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        expect($this->calculator->derivedExcludedScore($this->server))->toBe(0);
    });

    it('returns 0 when no completed backup exists', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::DERIVED]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        expect($this->calculator->derivedExcludedScore($this->server))->toBe(0);
    });

    it('returns 10 when no DERIVED items are present in snapshot', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::DERIVED]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        expect($this->calculator->derivedExcludedScore($this->server))->toBe(10);
    });

    it('returns 10 when no DERIVED items exist at all', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => Classification::factory()->create(['data_nature' => DataNature::PERSISTENT]),
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        expect($this->calculator->derivedExcludedScore($this->server))->toBe(10);
    });

    it('returns 0 when any DERIVED item is present in snapshot', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
        ]);

        $classification = Classification::factory()->create(['data_nature' => DataNature::DERIVED]);
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $classification->id,
            'storage_item_id' => $storageItem->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data', '/srv/cache']],
        ]);

        expect($this->calculator->derivedExcludedScore($this->server))->toBe(0);
    });
});

describe('restoreSafetyScore', function (): void {
    it('returns null when server has no Proxmox guest with escalated path', function (): void {
        expect($this->calculator->restoreSafetyScore($this->server))->toBeNull();
    });

    it('returns 0 when escalated advisory exists but linked restore safety result is not PASSED', function (): void {
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $advisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'last_restore_safety_result_id' => null,
        ]);

        $restoreSafetyRun = VerificationRun::factory()->failed()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
        ]);

        $advisory->update(['last_restore_safety_result_id' => $restoreSafetyRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });

    it('returns 10 when restore safety result is PASSED', function (): void {
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $advisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'last_restore_safety_result_id' => null,
        ]);

        $restoreSafetyRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);

        $advisory->update(['last_restore_safety_result_id' => $restoreSafetyRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(10);
    });

    it('returns 0 when restore safety result is FAILED', function (): void {
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $advisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'last_restore_safety_result_id' => null,
        ]);

        $restoreSafetyRun = VerificationRun::factory()->failed()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
        ]);

        $advisory->update(['last_restore_safety_result_id' => $restoreSafetyRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });

    it('returns 0 when advisory exists but linked run is null', function (): void {
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'last_restore_safety_result_id' => null,
        ]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });

    it('returns null when server has only stale advisories', function (): void {
        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $advisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'status' => DiskLayoutAdvisoryStatus::STALE,
            'last_restore_safety_result_id' => null,
        ]);

        $restoreSafetyRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);

        $advisory->update(['last_restore_safety_result_id' => $restoreSafetyRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBeNull();
    });

    it('uses the active advisory last result when stale and active advisories coexist', function (): void {
        $staleStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $staleAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $staleStorage->id,
            'status' => DiskLayoutAdvisoryStatus::STALE,
            'last_restore_safety_result_id' => null,
        ]);

        $staleRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);
        $staleAdvisory->update(['last_restore_safety_result_id' => $staleRun->id]);

        $activeStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $activeAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $activeStorage->id,
            'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
            'last_restore_safety_result_id' => null,
        ]);

        $activeRun = VerificationRun::factory()->failed()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
        ]);
        $activeAdvisory->update(['last_restore_safety_result_id' => $activeRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });
});

describe('verifiedRestoreScore', function (): void {
    it('returns 0 when no finalized plan exists', function (): void {
        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(0);
    });

    it('returns 0 when no PASSED restore test exists', function (): void {
        BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(0);
    });

    it('returns 0 when PASSED restore test is outside the interval window', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080, // 7 days
        ]);
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(10), // outside 7-day window
        ]);

        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(0);
    });

    it('returns 20 + foldedWeight when PASSED restore test within window and no N/A components', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        // Add a DB dump so DB component applies
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3), // within 7-day window
        ]);

        // No Proxmox guest, so restore-safety folds (10), DB applies (no fold)
        // foldedWeight = 10, so verified restore = 20 + 10 = 30
        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(30);
    });

    it('folds DB weight (20) when no DB detected', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        // No DB backup - no db_dumps in manifest
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // No DB (fold 20) + no Proxmox (fold 10) = foldedWeight 30
        // verified restore = 20 + 30 = 50
        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(50);
    });

    it('folds restore-safety weight (10) when no Proxmox guest with escalated path', function (): void {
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
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // DB applies, no Proxmox (fold 10) = foldedWeight 10
        // verified restore = 20 + 10 = 30
        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(30);
    });

    it('folds both DB and restore-safety when neither applies', function (): void {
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
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // No DB (fold 20) + no Proxmox (fold 10) = foldedWeight 30
        // verified restore = 20 + 30 = 50
        expect($this->calculator->verifiedRestoreScore($this->server))->toBe(50);
    });
});

describe('calculate', function (): void {
    it('persists a RecoveryScore row with calculated_at set', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        // Update manifest to include the staging directory path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [
                    '/srv/data',
                    $stagingDir,
                ]]
            ),
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $persistentClassification->id,
            'storage_item_id' => $persistentStorage->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        // Add DERIVED item (excluded)
        $derivedClassification = Classification::factory()->create([
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        $restoreTest = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score)->toBeInstanceOf(RecoveryScore::class)
            ->and($score->server_id)->toBe($this->server->id)
            ->and($score->calculated_at)->not->toBeNull()
            ->and($score->verification_run_id)->toBe($restoreTest->id)
            ->and($score->backup_completed_score)->toBe(20)
            ->and($score->db_dump_integrity_score)->toBe(20)
            ->and($score->persistent_volumes_score)->toBe(20)
            ->and($score->derived_excluded_score)->toBe(10)
            ->and($score->restore_safety_score)->toBeNull()
            ->and($score->verified_restore_score)->toBe(30) // 20 + folded 10 (restore-safety)
            ->and($score->total)->toBe(100)
            ->and($score->staleness_capped)->toBeFalse()
            ->and($score->unknown_data_penalty)->toBe(0);
    });

    it('stores null for N/A components', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        // No DB backup
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        // Persistent item
        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $persistentClassification->id,
            'storage_item_id' => $persistentStorage->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
        ]);

        // DERIVED excluded
        $derivedClassification = Classification::factory()->create([
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->db_dump_integrity_score)->toBeNull()
            ->and($score->restore_safety_score)->toBeNull()
            ->and($score->verified_restore_score)->toBe(50) // 20 + 20 (DB) + 10 (restore-safety)
            ->and($score->total)->toBe(100); // 20 + 20 + 10 + 50 = 100
    });

    it('calculates total correctly when some components are 0', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        // No backup completed - create a FAILED backup
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::FAILED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        // Persistent item NOT included
        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $persistentClassification->id,
            'storage_item_id' => $persistentStorage->id,
            'policy' => Policy::REQUIRED,
            'included' => false,
        ]);

        // DERIVED item INCLUDED (bad)
        $derivedClassification = Classification::factory()->create([
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
        ]);
        BackupPlanItem::factory()->create([
            'plan_id' => $plan->id,
            'classification_id' => $derivedClassification->id,
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => true,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        // backup: 0, db: null, persistent: 0, derived: 0, restore-safety: null, verified: 50
        expect($score->backup_completed_score)->toBe(0)
            ->and($score->db_dump_integrity_score)->toBeNull()
            ->and($score->persistent_volumes_score)->toBe(0)
            ->and($score->derived_excluded_score)->toBe(0)
            ->and($score->restore_safety_score)->toBeNull()
            ->and($score->verified_restore_score)->toBe(50) // folded 20+10+20
            ->and($score->total)->toBe(50);
    });

    it('includes restore safety score when Proxmox guest with escalated path and PASSED result', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        // Update manifest to include the staging directory path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [
                    '/srv/data',
                    $stagingDir,
                ]]
            ),
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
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
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $advisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
        ]);

        $restoreSafetyRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);

        $advisory->update(['last_restore_safety_result_id' => $restoreSafetyRun->id]);

        $restoreTest = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        expect($score->restore_safety_score)->toBe(10)
            ->and($score->verified_restore_score)->toBe(20) // no fold for restore-safety since it applies
            ->and($score->total)->toBe(100); // 20+20+20+10+10+20 = 100
    });
    it('returns 0 for restore safety and no fold-back when advisory present but no safety result', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        // Update manifest to include the staging directory path
        $stagingDir = "/var/tmp/stratum/{$backup->server_id}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [
                    '/srv/data',
                    $stagingDir,
                ]]
            ),
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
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
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
        DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $storageItem->id,
            'last_restore_safety_result_id' => null,
        ]);

        $restoreTest = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        // Advisory exists → restore-safety applies → scored 0 (no linked run), NOT folded
        // backup: 20, db: 20, persistent: 20, derived: 10, restore-safety: 0, verified: 20
        expect($score->restore_safety_score)->toBe(0)
            ->and($score->verified_restore_score)->toBe(20) // no fold-back
            ->and($score->total)->toBe(90);
    });
});

describe('N/A fold-back integration', function (): void {
    it('folds DB weight when no DB detected and verified restore passes', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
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
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        // backup: 20, db: null (fold 20), persistent: 20, derived: 10, restore-safety: null (fold 10), verified: 50
        // total = 20 + 20 + 10 + 50 = 100
        expect($score->db_dump_integrity_score)->toBeNull()
            ->and($score->restore_safety_score)->toBeNull()
            ->and($score->verified_restore_score)->toBe(50)
            ->and($score->total)->toBe(100);
    });

    it('folds restore-safety weight when no Proxmox guest and verified restore passes', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => [
                'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                'snapshot_paths' => ['/srv/data'],
            ],
        ]);

        // Update manifest to include the staging directory path
        $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
        $backup->update([
            'manifest' => array_merge(
                $backup->manifest,
                ['snapshot_paths' => [
                    '/srv/data',
                    $stagingDir,
                ]]
            ),
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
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
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        // backup: 20, db: null (fold 20), persistent: 20, derived: 10, restore-safety: null (fold 10), verified: 50
        // total = 20 + 20 + 10 + 50 = 100
        expect($score->db_dump_integrity_score)->toBe(20)
            ->and($score->restore_safety_score)->toBeNull()
            ->and($score->persistent_volumes_score)->toBe(20)
            ->and($score->derived_excluded_score)->toBe(10)
            ->and($score->verified_restore_score)->toBe(30)
            ->and($score->total)->toBe(100);
    });

    it('keeps max total at 100 when both DB and restore-safety are N/A', function (): void {
        $plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now(),
            'blocked_reason' => null,
            'verification_restore_interval_minutes' => 10080,
            'unknown_size_bytes' => 0,
            'total_size_bytes' => 100_000_000_000,
        ]);

        $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data']);
        $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache']);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => ['/srv/data']],
        ]);

        $persistentClassification = Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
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
            'storage_item_id' => $derivedStorage->id,
            'policy' => Policy::EXCLUDE,
            'included' => false,
        ]);

        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        $score = $this->calculator->calculate($this->server);

        // backup: 20, db: null (fold 20), persistent: 20, derived: 10, restore-safety: null (fold 10), verified: 50
        expect($score->total)->toBe(100);
    });

    describe('failureDetails', function (): void {
        it('returns concrete lines for every failing component when no completed backup and no plan', function (): void {
            expect($this->calculator->failureDetails($this->server))->toBe([
                'backup_completed_score' => ['No completed backup yet.'],
                'persistent_volumes_score' => ['No completed backup to check.'],
                'derived_excluded_score' => ['No completed backup to check.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns persistent_volumes_score no-plan line when backup exists but no finalized plan', function (): void {
            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => []],
            ]);

            VerificationRun::factory()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_TEST,
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now(),
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'persistent_volumes_score' => ['No finalized backup plan to check.'],
                'derived_excluded_score' => ['No finalized backup plan to check.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns db_dump_integrity_score lines for non-ok dumps and missing staging dir', function (): void {
            $backup = Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => [
                    'db_dumps' => [
                        ['engine' => 'postgresql', 'status' => 'failed'],
                        ['engine' => 'mysql', 'status' => 'skipped'],
                    ],
                    'snapshot_paths' => [],
                ],
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'db_dump_integrity_score' => [
                    'postgresql dump failed',
                    'mysql dump skipped',
                    'The dump staging directory is not in the latest snapshot.',
                ],
                'persistent_volumes_score' => ['No finalized backup plan to check.'],
                'derived_excluded_score' => ['No finalized backup plan to check.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns db_dump_integrity_score staging line only when dumps are ok', function (): void {
            $backup = Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => [
                    'db_dumps' => [
                        ['engine' => 'postgresql', 'status' => 'ok'],
                    ],
                    'snapshot_paths' => [],
                ],
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'db_dump_integrity_score' => [
                    'The dump staging directory is not in the latest snapshot.',
                ],
                'persistent_volumes_score' => ['No finalized backup plan to check.'],
                'derived_excluded_score' => ['No finalized backup plan to check.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns persistent_volumes_score line for missing persistent required item', function (): void {
            $plan = BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now(),
                'blocked_reason' => null,
            ]);

            $classification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
            $storageItem = StorageItem::factory()->create([
                'server_id' => $this->server->id,
                'host_path' => '/srv/data',
                'mount_path' => '/data',
                'size_bytes' => 1048576,
            ]);
            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'classification_id' => $classification->id,
                'storage_item_id' => $storageItem->id,
                'policy' => Policy::REQUIRED,
                'included' => true,
            ]);

            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => ['/other/path']],
            ]);

            VerificationRun::factory()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_TEST,
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now(),
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'persistent_volumes_score' => ['/data /data (1 MB) is not in the latest backup.'],
            ]);
        });

        it('returns derived_excluded_score line for derived item present in snapshot', function (): void {
            $plan = BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now(),
                'blocked_reason' => null,
            ]);

            $classification = Classification::factory()->create(['data_nature' => DataNature::DERIVED]);
            $storageItem = StorageItem::factory()->create([
                'server_id' => $this->server->id,
                'host_path' => '/srv/cache',
                'mount_path' => '/cache',
            ]);
            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'classification_id' => $classification->id,
                'storage_item_id' => $storageItem->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
            ]);

            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => ['/srv/cache']],
            ]);

            VerificationRun::factory()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_TEST,
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now(),
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'derived_excluded_score' => ['/cache /cache derived data is in the latest backup.'],
            ]);
        });

        it('returns restore_safety_score no-run line when advisory exists but no run', function (): void {
            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => []],
            ]);

            $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
            DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $storageItem->id,
                'last_restore_safety_result_id' => null,
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'persistent_volumes_score' => ['No finalized backup plan to check.'],
                'derived_excluded_score' => ['No finalized backup plan to check.'],
                'restore_safety_score' => ['No restore-safety run yet.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns restore_safety_score failed line with reasons', function (): void {
            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => []],
            ]);

            $storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $storageItem->id,
                'last_restore_safety_result_id' => null,
            ]);

            $run = VerificationRun::factory()->failed()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_SAFETY,
                'results' => ['reasons' => ['Guest type unknown']],
            ]);

            $advisory->update(['last_restore_safety_result_id' => $run->id]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'persistent_volumes_score' => ['No finalized backup plan to check.'],
                'derived_excluded_score' => ['No finalized backup plan to check.'],
                'restore_safety_score' => ['The restore-safety run failed: Guest type unknown.'],
                'verified_restore_score' => ['No finalized backup plan.'],
            ]);
        });

        it('returns verified_restore_score no-passed-run line', function (): void {
            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => []],
            ]);

            BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now(),
                'blocked_reason' => null,
                'verification_restore_interval_minutes' => 10080,
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'verified_restore_score' => ['No passed verified restore test.'],
            ]);
        });

        it('returns verified_restore_score stale line', function (): void {
            $plan = BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now(),
                'blocked_reason' => null,
                'verification_restore_interval_minutes' => 10080,
            ]);

            Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => ['snapshot_paths' => []],
            ]);

            VerificationRun::factory()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_TEST,
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now()->subDays(10),
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([
                'verified_restore_score' => ['The latest passed run is older than the verification window.'],
            ]);
        });

        it('returns no key for a passing component', function (): void {
            $plan = BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now(),
                'blocked_reason' => null,
                'verification_restore_interval_minutes' => 10080,
                'unknown_size_bytes' => 0,
                'total_size_bytes' => 100_000_000_000,
            ]);

            $persistentStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/data', 'mount_path' => '/data', 'size_bytes' => 1048576]);
            $derivedStorage = StorageItem::factory()->create(['server_id' => $this->server->id, 'host_path' => '/srv/cache', 'mount_path' => '/cache']);

            $backup = Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now(),
                'manifest' => [
                    'db_dumps' => [['engine' => 'postgresql', 'status' => 'ok']],
                    'snapshot_paths' => ['/srv/data'],
                ],
            ]);

            $stagingDir = "/var/tmp/stratum/{$this->server->getKey()}/{$backup->getKey()}/dumps";
            $backup->update([
                'manifest' => array_merge($backup->manifest, ['snapshot_paths' => ['/srv/data', $stagingDir]]),
            ]);

            $persistentClassification = Classification::factory()->create(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);
            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'classification_id' => $persistentClassification->id,
                'storage_item_id' => $persistentStorage->id,
                'policy' => Policy::REQUIRED,
                'included' => true,
            ]);

            $derivedClassification = Classification::factory()->create(['data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT]);
            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'classification_id' => $derivedClassification->id,
                'storage_item_id' => $derivedStorage->id,
                'policy' => Policy::EXCLUDE,
                'included' => false,
            ]);

            VerificationRun::factory()->create([
                'server_id' => $this->server->id,
                'kind' => VerificationRunKind::RESTORE_TEST,
                'status' => VerificationRunStatus::PASSED,
                'completed_at' => now()->subDays(3),
            ]);

            expect($this->calculator->failureDetails($this->server))->toBe([]);
        });
    });
});

describe('advisory pick determinism', function (): void {
    it('picks the newest qualifying advisory when older is inserted first', function (): void {
        $olderStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $olderAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $olderStorage->id,
            'created_at' => now()->subDay(),
        ]);
        $olderRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);
        $olderAdvisory->update(['last_restore_safety_result_id' => $olderRun->id]);

        $newerStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $newerAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $newerStorage->id,
            'created_at' => now(),
        ]);
        $newerRun = VerificationRun::factory()->failed()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
        ]);
        $newerAdvisory->update(['last_restore_safety_result_id' => $newerRun->id]);

        // Newest advisory's result is FAILED -> restore safety score 0.
        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });

    it('picks the newest qualifying advisory regardless of insertion order', function (): void {
        // Insert newer first, then older.
        $newerStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $newerAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $newerStorage->id,
            'created_at' => now(),
        ]);
        $newerRun = VerificationRun::factory()->failed()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
        ]);
        $newerAdvisory->update(['last_restore_safety_result_id' => $newerRun->id]);

        $olderStorage = StorageItem::factory()->create(['server_id' => $this->server->id]);
        $olderAdvisory = DiskLayoutAdvisory::factory()->create([
            'storage_item_id' => $olderStorage->id,
            'created_at' => now()->subDay(),
        ]);
        $olderRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now(),
        ]);
        $olderAdvisory->update(['last_restore_safety_result_id' => $olderRun->id]);

        expect($this->calculator->restoreSafetyScore($this->server))->toBe(0);
    });
});
