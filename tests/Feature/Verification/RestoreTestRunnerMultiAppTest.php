<?php

use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Tier;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Alert;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;

beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);
});

it('prepare creates one PENDING row per subject in selector order', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Second subject with a LARGER storage item so it sorts first.
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
    ]);

    $secondStorageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'second-db',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/second-db/_data',
        'docker_volume_name' => 'second-db',
        'size_bytes' => 2 * 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $secondStorageItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->prepare($run);

    $rows = VerificationRunApplication::where('verification_run_id', $run->id)
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->application_name)->toBe($secondApplication->name)
        ->and($rows[0]->status)->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[1]->application_name)->toBe($application->name)
        ->and($rows[1]->status)->toBe(VerificationRunApplicationStatus::PENDING);
});

it('prepare is idempotent: a second call creates no duplicates and makes no remote call', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->prepare($run);

    $beforeCount = count($executed);
    $beforeRows = VerificationRunApplication::where('verification_run_id', $run->id)->count();

    $runner->prepare($run);

    expect(count($executed))->toBe($beforeCount)
        ->and(VerificationRunApplication::where('verification_run_id', $run->id)->count())->toBe($beforeRows);
});

it('prepare fails the run when no completed backup exists', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    $backup->update(['status' => BackupStatus::RUNNING]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->prepare($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No completed restorable backup')
        ->and(VerificationRunApplication::where('verification_run_id', $run->id)->count())->toBe(0);
});

it('prepare fails the run when the selector returns no application', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed);

    $selector = Mockery::mock(RestoreTestSubjectSelector::class);
    $selector->shouldReceive('select')->once()->andReturn(collect());

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor),
        new RestoreTreeRetention($executor),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
    );

    $runner->prepare($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('No application with image')
        ->and(VerificationRunApplication::where('verification_run_id', $run->id)->count())->toBe(0);
});

it('prepare snapshots the application name', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $originalName = $application->name;

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->prepare($run);

    $application->update(['name' => 'renamed-app']);

    $row = VerificationRunApplication::where('verification_run_id', $run->id)->first();

    expect($row->application_name)->toBe($originalName);
});

it('prepare pins backup_id and disk_space in results', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->prepare($run);

    $run->refresh();

    expect($run->results['backup_id'])->toBe($backup->getKey())
        ->and($run->results['disk_space'])->toBeArray()
        ->and($run->results['disk_space']['sufficient'])->toBeTrue();
});

it('prepare fails before any child row when scratch space is insufficient', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed, ['free_bytes' => 0]);
    $runner->prepare($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['error'])->toContain('Insufficient disk space for restore test')
        ->and($run->results['disk_space']['sufficient'])->toBeFalse()
        ->and(VerificationRunApplication::where('verification_run_id', $run->id)->count())->toBe(0);
});

it('finalize marks an all-passed run PASSED with healthy health_check, max RTO, no error, and preserved disk_space', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update([
        'results' => [
            'backup_id' => $backup->getKey(),
            'disk_space' => ['sufficient' => true],
            'restore_safety' => 'pass',
        ],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 4,
    ]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $secondApplication->id,
        'application_name' => $secondApplication->name,
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 9,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->rto_seconds)->toBe(9)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and(array_key_exists('error', $run->results ?? []))->toBeFalse()
        ->and($run->results['disk_space'])->toBe(['sufficient' => true])
        ->and($run->results['backup_id'])->toBe($backup->getKey())
        ->and($run->results['restore_safety'])->toBe('pass')
        ->and($run->completed_at)->not->toBeNull();
});

it('finalize marks a run with one failed child as FAILED with an error naming it', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 5,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toBe('Failed applications: '.$application->name);
});

it('finalize sets the run RTO to the maximum child RTO across children', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 3,
    ]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $secondApplication->id,
        'application_name' => $secondApplication->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 8,
    ]);

    $thirdApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/redis:latest',
        'name' => 'third-app',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $thirdApplication->id,
        'application_name' => 'null-rto-app',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => null,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->rto_seconds)->toBe(8);
});

it('finalize writes the verification audit row', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 5,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $log = AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole();

    expect($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->resource_id)->toBe($run->id);
});

it('finalize marks a zero-child run as FAILED with No application results recorded', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->rto_seconds)->toBeNull()
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toBe('No application results recorded');
});

it('finalize fires the verification failure alert on a failed run with the same error text', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 5,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $alerts = Alert::where('alert_type', AlertType::VERIFICATION_FAILED)->get();

    expect($alerts)->toHaveCount(1)
        ->and($alerts->first()->context['error'])->toBe('Failed applications: '.$application->name);
});

it('verifyNext processes exactly one PENDING child and leaves the rest', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
        'container_name' => 'second-app',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $secondApplication->id,
        'application_name' => $secondApplication->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    expect($runner->verifyNext($run))->toBeTrue();

    $rows = VerificationRunApplication::where('verification_run_id', $run->id)->orderBy('id')->get();

    expect($rows[0]->status)->not->toBe(VerificationRunApplicationStatus::PENDING)
        ->and($rows[1]->status)->toBe(VerificationRunApplicationStatus::PENDING);
});

it('verifyNext records an error for a failed child', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed, [
        'health_inspects' => [['stdout' => '{"Running":true,"Health":{"Status":"unhealthy"}}']],
    ]);

    expect($runner->verifyNext($run))->toBeFalse();

    $child = VerificationRunApplication::where('verification_run_id', $run->id)->first();

    expect($child->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($child->health_check)->toBe('unhealthy')
        ->and($child->rto_seconds)->not->toBeNull()
        ->and($child->completed_at)->not->toBeNull()
        ->and($child->error)->not->toBeNull();
});

it('verifyNext runs the restore-safety check only for the first child', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'mount_path' => '/srv/jellyfin/cache',
    ]);

    DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $storageItem->id,
    ]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
        'container_name' => 'second-app',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $secondApplication->id,
        'application_name' => $secondApplication->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->verifyNext($run);

    $safetyAfterFirst = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->count();

    expect($safetyAfterFirst)->toBe(1)
        ->and($run->fresh()->results['restore_safety'] ?? null)->not->toBeNull();

    $executed2 = [];
    $runner2 = jobMakeRunner($server, $executed2);
    $runner2->verifyNext($run);

    $safetyAfterSecond = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->count();

    expect($safetyAfterSecond)->toBe(1);
});

it('verifyNext returns false when no PENDING child remains', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    expect($runner->verifyNext($run))->toBeFalse();
});

it('verifyNext sets the child timestamps', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    $child = VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->verifyNext($run);

    $child->refresh();

    expect($child->started_at)->not->toBeNull()
        ->and($child->completed_at)->not->toBeNull();
});

it('verifyNext uses the pinned backup even when a newer backup exists', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $backup->update(['snapshot_id' => 'pinned-snapshot']);

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $backup->repository_id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'newer-snapshot',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->verifyNext($run);

    $commands = implode("\n", $executed);

    expect($commands)->toContain('pinned-snapshot')
        ->and($commands)->not->toContain('newer-snapshot');
});

it('verifyNext marks the child FAILED when verifyApplication throws', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    // Force a real throw from inside verifyApplication.
    $application->update(['runtime_env' => null]);

    $child = VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    $thrown = null;
    try {
        $runner->verifyNext($run);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull();

    $child->refresh();

    expect($child->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($child->error)->toBe($thrown->getMessage())
        ->and($child->completed_at)->not->toBeNull();
});

it('verifyNext marks a child FAILED with the deleted message when its application is gone', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update(['results' => ['backup_id' => $backup->getKey()]]);

    $child = VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
    ]);

    $application->delete();

    $executed = [];
    $runner = jobMakeRunner($server, $executed);

    $thrown = null;
    try {
        $runner->verifyNext($run);
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toBe('Application no longer exists');

    $child->refresh();

    expect($child->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($child->error)->toBe('Application no longer exists')
        ->and($child->completed_at)->not->toBeNull();
});

it('finalize fails an all-PENDING child set (every child must be PASSED)', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PENDING,
        'health_check' => 'healthy',
        'rto_seconds' => 5,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and($run->results['error'])->toBe('Failed applications: ');
});

it('finalize fails a mixed PASSED+FAILED set naming only failed apps and using first failed health', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 3,
    ]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'second-app',
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $secondApplication->id,
        'application_name' => $secondApplication->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'degraded',
        'rto_seconds' => 8,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('degraded')
        ->and($run->results['error'])->toBe('Failed applications: '.$secondApplication->name)
        ->and($run->rto_seconds)->toBe(8);
});

it('finalize writes exactly one SUCCESS verification audit row and no failure alert on a PASSED run', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 4,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and(AuditLog::where('action', AuditAction::VERIFICATION_RUN)->where('result', AuditResult::SUCCESS)->count())->toBe(1)
        ->and(Alert::where('alert_type', AlertType::VERIFICATION_FAILED)->count())->toBe(0);
});

it('finalize preserves backup_id, disk_space, and restore_safety in results on a failed run', function (): void {
    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $run->update([
        'results' => [
            'backup_id' => $backup->getKey(),
            'disk_space' => ['sufficient' => true],
            'restore_safety' => 'pass',
        ],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => $application->name,
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 5,
    ]);

    $executed = [];
    $runner = jobMakeRunner($server, $executed);
    $runner->finalize($run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['backup_id'])->toBe($backup->getKey())
        ->and($run->results['disk_space'])->toBe(['sufficient' => true])
        ->and($run->results['restore_safety'])->toBe('pass')
        ->and($run->results['health_check'])->toBe('unhealthy')
        ->and(array_key_exists('error', $run->results ?? []))->toBeTrue();
});
