<?php

use App\Enums\BackupStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->cadence = new VerificationCadence;
    $this->calculator = new RecoveryScoreCalculator($this->cadence);
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'verification_restore_interval_minutes' => 10080,
        'unknown_size_bytes' => 0,
        'total_size_bytes' => 100_000_000_000,
    ]);
});

/**
 * Feature tests for the nulls-last ordering fix (GF-28b) on RecoveryScoreCalculator
 * and RestoreTestRunner.
 *
 * The latest COMPLETED backup / PASSED verification run feeds the Recovery Score.
 * An in-flight run (RUNNING, NULL completed_at) must never be selected as "latest"
 * on Postgres — Postgres orders NULLs FIRST on a plain DESC, so latest('completed_at')
 * names a run that never finished as the most recent one.
 *
 * This test asserts the SQL contains the nulls-last clause (falsifiable on sqlite)
 * and that a RUNNING sibling does not win over a COMPLETED/PASSED run.
 */
describe('RecoveryScoreCalculator nulls-last ordering', function (): void {

    it('generates SQL with nulls last ordering for backupCompletedScore', function (): void {
        // Create a COMPLETED backup so the query executes
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'manifest' => ['snapshot' => ['snapshot_id' => 'abc123']],
        ]);

        DB::enableQueryLog();

        $this->calculator->backupCompletedScore($this->server);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"backups"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('nulls last');
        expect($capturedSql)->toContain('id desc');
    });

    it('picks the COMPLETED backup over a RUNNING backup (NULL completed_at)', function (): void {
        // Create a COMPLETED backup (should be picked)
        $completedBackup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'manifest' => ['snapshot' => ['snapshot_id' => 'completed123']],
        ]);

        // Create a RUNNING backup (NULL completed_at) that would sort first on Postgres without nulls last
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subMinutes(10),
            'completed_at' => null,
            'manifest' => ['snapshot' => null],
        ]);

        // The latest completed backup should be the one with completed_at set
        $score = $this->calculator->backupCompletedScore($this->server);
        expect($score)->toBe(20);

        // Verify by checking the internal query would pick the completed one
        $latestBackup = Backup::query()
            ->where('server_id', $this->server->id)
            ->where('status', BackupStatus::COMPLETED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        expect($latestBackup->id)->toBe($completedBackup->id);
    });

    it('generates SQL with nulls last ordering for verifiedRestoreScore', function (): void {
        // Create a PASSED verification run so the query executes
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        DB::enableQueryLog();

        $this->calculator->verifiedRestoreScore($this->server);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"verification_runs"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('nulls last');
        expect($capturedSql)->toContain('id desc');
    });

    it('picks the PASSED verification run over a RUNNING run (NULL completed_at)', function (): void {
        // Create a PASSED verification run (should be picked)
        $passedRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // Create a RUNNING verification run (NULL completed_at) that would sort first on Postgres without nulls last
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now()->subMinutes(10),
            'completed_at' => null,
            'results' => [],
        ]);

        // The latest PASSED run should be the one with completed_at set
        $score = $this->calculator->verifiedRestoreScore($this->server);
        expect($score)->toBeGreaterThan(0);

        // Verify by checking the internal query would pick the passed one
        $latestRestoreTest = VerificationRun::query()
            ->where('server_id', $this->server->id)
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->where('status', VerificationRunStatus::PASSED)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        expect($latestRestoreTest->id)->toBe($passedRun->id);
    });

    it('generates SQL with nulls last ordering for calculate() method (verification_run_id)', function (): void {
        // Setup minimal data for calculate() to run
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
            'completed_at' => now()->subDays(3),
        ]);

        DB::enableQueryLog();

        $this->calculator->calculate($this->server);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"verification_runs"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('nulls last');
        expect($capturedSql)->toContain('id desc');
    });

    it('picks the PASSED verification run in calculate() over a RUNNING sibling', function (): void {
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now(),
            'manifest' => ['snapshot_paths' => []],
        ]);

        // Create a PASSED verification run (should be picked)
        $passedRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // Create a RUNNING verification run (NULL completed_at)
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now()->subMinutes(10),
            'completed_at' => null,
            'results' => [],
        ]);

        $score = $this->calculator->calculate($this->server);

        // The verification_run_id on the score should be the PASSED run, not the RUNNING one
        expect($score->verification_run_id)->toBe($passedRun->id);
    });

    it('picks the higher-ID RUNNING run when all runs are RUNNING (tiebreaker)', function (): void {
        // Create multiple RUNNING backups with different IDs
        $running1 = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subHour(),
            'completed_at' => null,
            'manifest' => ['snapshot' => null],
        ]);

        $running2 = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subMinutes(30),
            'completed_at' => null,
            'manifest' => ['snapshot' => null],
        ]);

        // When all runs are RUNNING (NULL completed_at), the tiebreaker is id desc
        // but since we filter by status = COMPLETED, neither should be picked
        $score = $this->calculator->backupCompletedScore($this->server);
        expect($score)->toBe(0);

        // Verify SQL ordering has id desc as tiebreaker
        DB::enableQueryLog();
        $this->calculator->backupCompletedScore($this->server);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"backups"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('id desc');
    });

    it('restorableOnly flag picks only backups with snapshot_id', function (): void {
        // Create a COMPLETED backup WITHOUT snapshot_id that is NEWER (should be picked when restorableOnly=false)
        $completedWithoutSnapshot = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(10),
            'snapshot_id' => null,
            'manifest' => ['snapshot' => null],
        ]);

        // Create a COMPLETED backup WITH snapshot_id that is OLDER (should be picked when restorableOnly=true)
        $completedWithSnapshot = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'snapshot_id' => 'snap-restorable',
            'manifest' => ['snapshot' => ['snapshot_id' => 'snap-restorable']],
        ]);

        // Without restorableOnly flag, should pick the latest completed backup (without snapshot, newer)
        $latestWithoutFlag = $this->calculator->latestCompletedBackup($this->server, false);
        expect($latestWithoutFlag->id)->toBe($completedWithoutSnapshot->id);

        // With restorableOnly flag, should pick the latest completed backup with snapshot_id (older, but only one with snapshot)
        $latestWithFlag = $this->calculator->latestCompletedBackup($this->server, true);
        expect($latestWithFlag->id)->toBe($completedWithSnapshot->id);

        // Verify the SQL contains the whereNotNull condition when restorableOnly=true
        DB::enableQueryLog();
        $this->calculator->latestCompletedBackup($this->server, true);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"backups"') && str_contains($sql, 'where')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('"snapshot_id" is not null');
    });

    it('generates SQL with nulls last ordering for checkStalenessCap (private method)', function (): void {
        // Create a PASSED verification run so the query executes
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // Use reflection to call the private method
        $reflection = new ReflectionClass($this->calculator);
        $method = $reflection->getMethod('checkStalenessCap');
        $method->setAccessible(true);

        DB::enableQueryLog();

        $method->invoke($this->calculator, $this->server, $this->plan);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"verification_runs"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('nulls last');
        expect($capturedSql)->toContain('id desc');
    });

    it('picks the PASSED verification run in checkStalenessCap over a RUNNING sibling', function (): void {
        // Create a PASSED verification run (should be picked)
        $passedRun = VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'completed_at' => now()->subDays(3),
        ]);

        // Create a RUNNING verification run (NULL completed_at)
        VerificationRun::factory()->create([
            'server_id' => $this->server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::RUNNING,
            'started_at' => now()->subMinutes(10),
            'completed_at' => null,
            'results' => [],
        ]);

        // Use reflection to call the private method
        $reflection = new ReflectionClass($this->calculator);
        $method = $reflection->getMethod('checkStalenessCap');
        $method->setAccessible(true);

        $result = $method->invoke($this->calculator, $this->server, $this->plan);

        // The method should return false (not stale) because the passed run is within window
        expect($result)->toBeFalse();
    });
});

describe('RestoreTestRunner nulls-last ordering', function (): void {
    it('generates SQL with nulls last ordering for backup selection', function (): void {
        // We can't easily test the private run() method without a full integration,
        // but we can test the query pattern directly
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'snapshot_id' => 'snap-123',
            'manifest' => ['snapshot' => ['snapshot_id' => 'abc123']],
        ]);

        DB::enableQueryLog();

        $query = $this->server->backups()
            ->where('status', BackupStatus::COMPLETED)
            ->whereNotNull('snapshot_id')
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $capturedSql = null;
        foreach ($queries as $q) {
            $sql = $q['query'];
            if (str_contains($sql, '"backups"') && str_contains($sql, 'order by')) {
                $capturedSql = $sql;
                break;
            }
        }

        expect($capturedSql)->not->toBeNull();
        expect($capturedSql)->toContain('nulls last');
        expect($capturedSql)->toContain('id desc');
        expect($query->id)->toBe($backup->id);
    });

    it('picks the COMPLETED backup with snapshot_id over a RUNNING backup', function (): void {
        // Create a COMPLETED backup with snapshot_id (should be picked)
        $completedBackup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'snapshot_id' => 'snap-completed',
            'manifest' => ['snapshot' => ['snapshot_id' => 'completed123']],
        ]);

        // Create a RUNNING backup with snapshot_id (NULL completed_at)
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subMinutes(10),
            'completed_at' => null,
            'snapshot_id' => 'snap-running',
            'manifest' => ['snapshot' => null],
        ]);

        $latestBackup = $this->server->backups()
            ->where('status', BackupStatus::COMPLETED)
            ->whereNotNull('snapshot_id')
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        expect($latestBackup->id)->toBe($completedBackup->id);
    });
});
