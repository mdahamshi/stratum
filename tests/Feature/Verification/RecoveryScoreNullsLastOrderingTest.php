<?php

use App\Enums\BackupStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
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

    it('ignores RUNNING backups: backupCompletedScore stays 0 when every run is RUNNING (COMPLETED filter)', function (): void {
        // Two RUNNING rows share NULL completed_at, so an id desc tiebreaker would
        // decide between them — but the method under test filters status = COMPLETED,
        // so no RUNNING row can ever be selected and the score stays 0.
        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subHour(),
            'completed_at' => null,
            'manifest' => ['snapshot' => null],
        ]);

        Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::RUNNING,
            'started_at' => now()->subMinutes(30),
            'completed_at' => null,
            'manifest' => ['snapshot' => null],
        ]);

        expect($this->calculator->backupCompletedScore($this->server))->toBe(0)
            ->and($this->calculator->latestCompletedBackup($this->server))->toBeNull();
    });

    it('picks the higher-ID COMPLETED backup when completed_at ties at NULL (tiebreaker)', function (): void {
        // Both rows are COMPLETED with completed_at = NULL, so the first sort key
        // ties and only id desc can decide which backup the calculator chooses.
        $lowerId = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => null,
            'manifest' => ['snapshot' => ['snapshot_id' => 'lower-id-completed']],
        ]);

        $higherId = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => null,
            'manifest' => ['snapshot' => ['snapshot_id' => 'higher-id-completed']],
        ]);

        expect($higherId->id)->toBeGreaterThan($lowerId->id);

        $chosen = $this->calculator->latestCompletedBackup($this->server);

        expect($chosen)->not->toBeNull()
            ->and($chosen->id)->toBe($higherId->id)
            ->and($this->calculator->backupCompletedScore($this->server))->toBe(20);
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

    it('selects the correct backup via RestoreTestRunner with nulls-last ordering', function (): void {
        config([
            'verification.health_check_timeout_seconds' => 300,
            'backup.poll_interval_ms' => 10,
            'verification.poll_interval_ms' => 10,
        ]);

        $server = Server::factory()->create(['user_id' => $this->user->id]);
        $destination = BackupDestination::factory()->create([
            'driver' => 's3',
            'endpoint' => null,
            'bucket' => 'test-bucket',
            'access_key' => 'AKIA...',
            'secret_key' => 'secret...',
            'path_prefix' => 'test/repo',
        ]);
        $application = Application::factory()->create([
            'server_id' => $server->id,
            'image' => 'lscr.io/linuxserver/jellyfin:latest',
        ]);

        // Older COMPLETED backup (should NOT be selected)
        $olderBackup = Backup::factory()->create([
            'server_id' => $server->id,
            'repository_id' => backup_repository_for($server, $destination)->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(55),
            'snapshot_id' => 'snap-older',
            'manifest' => ['snapshot' => ['snapshot_id' => 'snap-older', 'paths' => ['/srv/jellyfin']]],
        ]);

        // Newer COMPLETED backup (should BE selected - nulls-last winner)
        $newerBackup = Backup::factory()->create([
            'server_id' => $server->id,
            'repository_id' => backup_repository_for($server, $destination)->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->subMinutes(10),
            'snapshot_id' => 'snap-newer',
            'manifest' => ['snapshot' => ['snapshot_id' => 'snap-newer', 'paths' => ['/srv/jellyfin']]],
        ]);

        // COMPLETED backup with NULL completed_at (data integrity issue - should sort LAST with nulls-last)
        // Without nulls-last, Postgres orders NULLs FIRST on DESC, so this would incorrectly win
        Backup::factory()->create([
            'server_id' => $server->id,
            'repository_id' => backup_repository_for($server, $destination)->id,
            'status' => BackupStatus::COMPLETED,
            'started_at' => now()->subMinutes(5),
            'completed_at' => null,
            'snapshot_id' => 'snap-null-completed',
            'manifest' => ['snapshot' => ['snapshot_id' => 'snap-null-completed', 'paths' => ['/srv/jellyfin']]],
        ]);

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
        ]);

        // The executor must return snapshot logs matching the backup that SHOULD be selected
        // (the newer COMPLETED one with snapshot_id = 'snap-newer')
        $executed = [];
        $runner = jobMakeRunner($server, $executed, [
            'snapshot_logs' => json_encode([['id' => 'snap-newer', 'paths' => ['/srv/jellyfin']]]),
        ]);
        runShippedRestoreTest($runner, $run);

        $run->refresh();

        // The run should pass and the results should reflect the selected backup
        expect($run->status)->toBe(VerificationRunStatus::PASSED)
            ->and($run->results['disk_space']['sufficient'])->toBeTrue();

        // Verify the restic restore was called with the correct snapshot_id (snap-newer)
        $restoreCmds = collect($executed)->filter(fn ($c) => str_contains($c, 'restic/restic') && str_contains($c, 'restore') && str_contains($c, '--target'));
        expect($restoreCmds)->toHaveCount(1);
        expect($restoreCmds->first())->toContain('snap-newer');
    });
});
