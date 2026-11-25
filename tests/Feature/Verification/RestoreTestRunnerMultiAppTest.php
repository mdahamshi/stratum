<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Contracts\StackDatabaseBooterInterface;
use App\Contracts\StackRestoreTesterInterface;
use App\Contracts\StackVerificationProjectBuilderInterface;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\MountType;
use App\Enums\ProxmoxGuestType;
use App\Enums\RestoreTestFailureClass;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\Tier;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Alert;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\ComposeInputResolver;
use App\Services\Shared\RootTree;
use App\Services\Verification\ManifestComposeScope;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\StackVerificationProjectInputs;
use App\Services\Verification\VerificationRunLifecycle;

beforeEach(function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);
    $this->rootTreeCalls = [];
});

/**
 * Create a recording RootTree for tests that manually instantiate RestoreTestRunner.
 * Returns the RootTree and stores the RecordingExecutor for test assertions.
 */
function recordingRootTreeForTest(ServerExecutor $executor): RootTree
{
    [$rootTree, $recordingExecutor] = recordingRootTree($executor);
    // Store the recording executor globally for test access
    $GLOBALS['__recording_executor'] = $recordingExecutor;

    return $rootTree;
}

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
    $selector->shouldReceive('selectUnits')->once()->andReturn(collect());

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        rootTree: recordingRootTreeForTest($executor),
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

/*
|--------------------------------------------------------------------------
| Stack verification (multi-app) — task-765
|--------------------------------------------------------------------------
*/

it('a two-service stack unit is prepared as one stack + two children, booted once, and persisted with per-service outcomes', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a second application in the same compose project (stack)
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    // Create ComposeStack record
    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
    ]);

    // Storage items for both apps
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Update backup manifest with compose files and db_dumps
    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'my-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/my-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "my-stack\0/opt/stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'My Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-my-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'my-stack',
            'workingDir' => '/opt/stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // The scratch-target preparation (chown) runs before the restic restore.
    $stackId = VerificationRunStack::where('verification_run_id', $run->id)->value('id');
    $stackTarget = '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-'.$stackId;
    $stackParent = dirname($stackTarget);
    $prepIndex = array_search(true, array_map(
        fn (string $command): bool => str_contains($command, $stackTarget)
            && str_contains($command, "-v '{$stackParent}':'{$stackParent}'"),
        $executed,
    ), true);
    $restoreIndex = array_search(true, array_map(
        fn (string $command): bool => str_contains($command, 'restic/restic')
            && str_contains($command, 'restore')
            && str_contains($command, '--target'),
        $executed,
    ), true);
    expect($prepIndex)->not->toBeFalse()
        ->and($restoreIndex)->not->toBeFalse()
        ->and($prepIndex)->toBeLessThan($restoreIndex);

    // One stack row created
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "my-stack\0/opt/stack"))
        ->and($stack->display_name)->toBe('My Stack')
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($stack->health_check)->toBe('healthy')
        ->and($stack->rto_seconds)->toBe(45);

    // Two child applications linked to the stack
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    // db child
    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($dbChild->health_check)->toBe('healthy')
        ->and($dbChild->rto_seconds)->toBe(45)
        ->and($dbChild->failure_class)->toBeNull();

    // web child
    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($webChild->health_check)->toBe('healthy')
        ->and($webChild->rto_seconds)->toBe(45)
        ->and($webChild->failure_class)->toBeNull();

    // Run-level results
    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->results['health_check'])->toBe('healthy')
        ->and(array_key_exists('error', $run->results ?? []))->toBeFalse()
        ->and($run->results['failure'] ?? null)->toBeNull();
});

it('a stack unit issues exactly one scratch-target prepare and one restic restore', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // A single-service compose stack exercises the stack path, never the
    // standalone application path.
    StorageItem::where('application_id', $application->id)->delete();

    $application->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'single-stack',
        'compose_working_dir' => '/opt/single-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'single-stack',
        'compose_working_dir' => '/opt/single-stack',
        'name_override' => 'Single Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'single-stack',
                    'working_dir' => '/opt/single-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/single-stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/lib/docker/volumes/postgres-data/_data',
            ]],
        ],
    ]);

    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: "single-stack\0/opt/single-stack",
                displayName: 'Single Stack',
                applications: collect([$application]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')->once()->andReturn([
        'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-single-stack',
        'deploy_path' => '/deploy',
        'compose_dir' => '/deploy/compose',
        'services' => [
            ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
        ],
        'volumes' => [],
        'databases' => [],
        'env' => null,
    ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->once()->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andReturn([
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 30,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
        ],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ]);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->once()->andReturn([
        'composeYaml' => ['/restored/opt/single-stack/docker-compose.yml' => 'version: "3"'],
        'bindMap' => [],
        'images' => ['db' => 'postgres:15'],
        'volumes' => [],
        'envPath' => null,
        'databases' => [],
        'projectName' => 'single-stack',
        'workingDir' => '/opt/single-stack',
    ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/lib/docker/volumes/postgres-data/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $stackId = VerificationRunStack::where('verification_run_id', $run->id)->value('id');
    $target = '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-'.$stackId;

    $prepares = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, '--entrypoint sh')
            && str_contains($command, 'chown')
            && str_contains($command, $target),
    ));

    $restores = array_values(array_filter(
        $executed,
        fn (string $command): bool => str_contains($command, 'restic/restic')
            && str_contains($command, ' restore ')
            && str_contains($command, '--target')
            && str_contains($command, $target),
    ));

    expect($prepares)->toHaveCount(1)
        ->and($restores)->toHaveCount(1);
});

it('a standalone app still uses the existing container path', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Ensure this app is NOT part of a stack
    $application->update([
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_service' => null,
    ]);

    // Create a storage item for the standalone app with a unique mount_path
    $standaloneStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-data',
        'mount_path' => '/config',
        'host_path' => '/var/lib/docker/volumes/jellyfin-data/_data',
        'docker_volume_name' => 'jellyfin-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $standaloneStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    // Create another app that IS in a stack
    $stackApp = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'stack-web',
        'container_name' => 'stack-web',
        'compose_project' => 'other-stack',
        'compose_working_dir' => '/opt/other',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $stackStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $stackApp->id,
        'name' => 'nginx-data',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-data/_data',
        'docker_volume_name' => 'nginx-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $stackStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'other-stack',
        'compose_working_dir' => '/opt/other',
    ]);

    // Mock selector to return one Stack subject and one Application subject
    $stackKey = "other-stack\0/opt/other";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'other-stack',
                applications: collect([$stackApp]),
                size: 512 * 1024 * 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Application,
                key: 'app-'.$application->getKey(),
                displayName: $application->displayName(),
                applications: collect([$application]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services for the stack path
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            []
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-other-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'nginx-data', 'source' => '/restored/nginx-data', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 30,
            'services' => [
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/jellyfin-data/_data',
            '/var/lib/docker/volumes/nginx-data/_data',
        ],
    ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/other/docker-compose.yml' => 'version: "3"',
                '/restored/opt/other/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'nginx-data', 'source' => '/restored/nginx-data', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/other/.env',
            'databases' => [],
            'projectName' => 'other-stack',
            'workingDir' => '/opt/other',
        ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Should have one stack row for the stack app
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "other-stack\0/opt/other"));

    // Two children: one with stack_id (stack app), one without (standalone)
    $children = VerificationRunApplication::where('verification_run_id', $run->id)->orderBy('id')->get();
    expect($children)->toHaveCount(2);

    $standaloneChild = $children->firstWhere('verification_run_stack_id', null);
    expect($standaloneChild)->not->toBeNull()
        ->and($standaloneChild->application_name)->toBe($application->name);

    $stackChild = $children->firstWhere('verification_run_stack_id', $stack->id);
    expect($stackChild)->not->toBeNull()
        ->and($stackChild->application_name)->toBe('stack-web');

    // Both should pass
    expect($standaloneChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($stackChild->status)->toBe(VerificationRunApplicationStatus::PASSED);

    expect($run->status)->toBe(VerificationRunStatus::PASSED);
});

/*
|--------------------------------------------------------------------------
| Detect restored database volumes by live docker volume name — task-777
|--------------------------------------------------------------------------
*/

it('attributes a stack child using structured failing_service when the error contains a paren-form service name', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    StorageItem::where('application_id', $application->id)->delete();
    $application->update([
        'name' => 'db',
        'container_name' => 'db',
        'image' => 'postgres:15',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'jellyfin-db',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/jellyfin-db/_data',
        'docker_volume_name' => 'jellyfin-db',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
        'excluded_at' => null,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
            'snapshot' => [
                'snapshot_id' => 'abc123',
                'paths' => [
                    '/var/tmp/stratum/1/1/compose',
                    '/var/lib/docker/volumes/jellyfin-db/_data',
                ],
            ],
        ],
    ]);

    $selector = new RestoreTestSubjectSelector;

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/lib/docker/volumes/jellyfin-db/_data',
        ],
    ]);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')->once()->andReturn([
        'composeYaml' => [
            '/restored/opt/stack/docker-compose.yml' => 'version: "3"',
            '/restored/opt/stack/.env' => 'POSTGRES_PASSWORD=secret',
        ],
        'bindMap' => [],
        'images' => [
            'db' => 'postgres:15',
            'web' => 'nginx:latest',
        ],
        'volumes' => [
            ['key' => 'jellyfin-db', 'source' => '/restored/jellyfin-db', 'destination' => '/var/lib/postgresql/data'],
        ],
        'envPath' => '/restored/opt/stack/.env',
        'databases' => [],
        'projectName' => 'my-stack',
        'workingDir' => '/opt/stack',
    ]);

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')->once()->andReturn([
        'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-my-stack',
        'deploy_path' => '/deploy',
        'compose_dir' => '/deploy/compose',
        'services' => [
            ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
            ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
        ],
        'binds' => [],
        'volumes' => [],
        'databases' => [],
        'env' => null,
        'error' => null,
    ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->once()->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andReturn([
        'status' => VerificationRunStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 30,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            'web' => ['state' => 'exited', 'health' => null, 'exit' => 1, 'exit_code' => 1],
        ],
        'error' => 'stack did not become ready (service: web)',
        'failure_class' => RestoreTestFailureClass::ServiceExited,
        'failing_service' => 'web',
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->error)->toBe('stack did not become ready (service: web)');

    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($webChild->failure_class)->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($webChild->error)->toBe('stack did not become ready (service: web)');

    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($dbChild->failure_class)->toBeNull();

    expect($run->results['failure']['service'])->toBe('web')
        ->and($run->results['failure']['application'])->toBe('web');
});

it('detects a restored database volume by its live docker volume name even when the compose key differs', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    $application->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'e6qutscmfwqblrleknuox7vm',
        'compose_working_dir' => '/opt/open-webui',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    // The DB application's only volume storage item uses a project-prefixed
    // docker volume name that differs from the declared compose key.
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $application->id,
        'name' => 'open-webui-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/e6qutscmfwqblrleknuox7vm_open-webui/_data',
        'docker_volume_name' => 'e6qutscmfwqblrleknuox7vm_open-webui',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'e6qutscmfwqblrleknuox7vm',
                    'working_dir' => '/opt/open-webui',
                    'files' => ['/var/tmp/stratum/1/1/compose/open-webui/docker-compose.yml', '/var/tmp/stratum/1/1/compose/open-webui/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/e6qutscmfwqblrleknuox7vm_open-webui/_data',
            ]],
        ],
    ]);

    $stackKey = "e6qutscmfwqblrleknuox7vm\0/opt/open-webui";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'e6qutscmfwqblrleknuox7vm',
                applications: collect([$application]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-open-webui',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
            ],
            'volumes' => [],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'open_webui',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['open-webui'],
                    'volume_declarations' => ['open-webui' => ['external' => false]],
                ],
            ],
            'env' => null,
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/open-webui/docker-compose.yml' => 'version: "3"',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
            ],
            'volumes' => [],
            'envPath' => null,
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'open_webui',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['open-webui'],
                    'volume_declarations' => ['open-webui' => ['external' => false]],
                ],
            ],
            'projectName' => 'e6qutscmfwqblrleknuox7vm',
            'workingDir' => '/opt/open-webui',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/e6qutscmfwqblrleknuox7vm_open-webui/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);
});

it('a failing stack marks the run failed with the stack failure class and service name in results.failure', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'fail-stack',
        'compose_working_dir' => '/opt/fail-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'fail-stack',
        'compose_working_dir' => '/opt/fail-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'fail-stack',
        'compose_working_dir' => '/opt/fail-stack',
        'name_override' => 'Fail Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'fail-stack',
                    'working_dir' => '/opt/fail-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/fail-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/fail-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'fail-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/fail-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "fail-stack\0/opt/fail-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Fail Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services with a FAILING result
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-fail-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/fail-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::FAILED,
            'health_check' => 'unhealthy',
            'rto_seconds' => 30,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'exited', 'health' => null, 'exit' => 1, 'exit_code' => 1],
            ],
            'error' => 'service web exited with code 1',
            'failure_class' => RestoreTestFailureClass::ServiceExited,
            'failing_service' => 'web',
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/fail-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/fail-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/fail-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/fail-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'fail-stack',
            'workingDir' => '/opt/fail-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Stack row should be FAILED
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "fail-stack\0/opt/fail-stack"))
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->failure_class)->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($stack->error)->toContain('service web exited');

    // Children: db passes, web fails with its own state
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($dbChild->health_check)->toBe('healthy')
        ->and($dbChild->failure_class)->toBeNull();

    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($webChild->health_check)->toBe('exited')
        ->and($webChild->failure_class)->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($webChild->error)->toContain('service web exited');

    // Run-level failure summary should reference the stack failure class and service name
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['failure']['class'])->toBe('service_exited')
        ->and($run->results['failure']['stack'])->toBe('Fail Stack')
        ->and($run->results['failure']['service'])->toBe('web')
        ->and($run->results['error'])->toContain('web');
});

it('a failed stack with a healthchecked service in starting state marks that child FAILED with aggregate failure and healthy sibling PASSED', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'starting-stack',
        'compose_working_dir' => '/opt/starting-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'starting-stack',
        'compose_working_dir' => '/opt/starting-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'starting-stack',
        'compose_working_dir' => '/opt/starting-stack',
        'name_override' => 'Starting Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'starting-stack',
                    'working_dir' => '/opt/starting-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/starting-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/starting-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'starting-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/starting-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "starting-stack\0/opt/starting-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Starting Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services with a FAILING result where db has health=starting (not healthy)
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-starting-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/starting-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    // The stack fails because db service has health=starting (not healthy)
    // web service is healthy
    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::FAILED,
            'health_check' => 'starting',  // aggregate from failing service
            'rto_seconds' => 30,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'starting', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => 'service db did not reach healthy state',
            'failure_class' => RestoreTestFailureClass::StackReadiness,
            'failing_service' => 'db',
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/starting-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/starting-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/starting-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/starting-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'starting-stack',
            'workingDir' => '/opt/starting-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Stack row should be FAILED
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "starting-stack\0/opt/starting-stack"))
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->failure_class)->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($stack->error)->toContain('service db did not reach healthy state')
        ->and($stack->health_check)->toBe('starting');

    // Children: db fails (health=starting), web passes (health=healthy)
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($dbChild->health_check)->toBe('starting')
        ->and($dbChild->failure_class)->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($dbChild->error)->toContain('service db did not reach healthy state');

    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($webChild->health_check)->toBe('healthy')
        ->and($webChild->failure_class)->toBeNull()
        ->and($webChild->error)->toBeNull();

    // Run-level failure summary should reference the stack failure class and service name
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['failure']['class'])->toBe('stack_readiness')
        ->and($run->results['failure']['stack'])->toBe('Starting Stack')
        ->and($run->results['failure']['service'])->toBe('db')
        ->and($run->results['error'])->toContain('db');
});

/*
|--------------------------------------------------------------------------
| Stack restore include paths (task-769)
|--------------------------------------------------------------------------
*/

it('stack verifyStack restic includes uses snapshot paths for compose/env/dumps and excludes target-prefixed paths', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'include-stack',
        'compose_working_dir' => '/opt/include-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    // A third service whose data volume is NOT in $snapshotPaths, so its db
    // dump must be restored from the backup.
    $thirdApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/redis:latest',
        'name' => 'cache',
        'container_name' => 'cache',
        'compose_project' => 'include-stack',
        'compose_working_dir' => '/opt/include-stack',
        'compose_service' => 'cache',
        'runtime_env' => ['REDIS_PASSWORD=secret'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'include-stack',
        'compose_working_dir' => '/opt/include-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'include-stack',
        'compose_working_dir' => '/opt/include-stack',
        'name_override' => 'Include Stack',
    ]);

    // Storage items for both apps - db has a docker volume, web has a docker volume
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Snapshot paths are restic backup ROOTS, not individual files: the two
    // docker volumes, the compose staging root, and the dump staging root.
    // The db dump should NOT be included in restic restore because the db volume IS in snapshot
    $snapshotPaths = [
        '/var/tmp/stratum/1/1/compose',
        '/var/tmp/stratum/1/1/dumps/',
        '/var/lib/docker/volumes/postgres-data/_data',
        '/var/lib/docker/volumes/nginx-cache/_data',
    ];

    // Update backup manifest with compose files and db_dumps
    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'include-stack',
                    'working_dir' => '/opt/include-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/include-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/include-stack/.env', '/var/tmp/stratum/1/1/compose-old/docker-compose.yml', '/outside/docker-compose.yml', '/outside/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'include-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/include-stack/db.sql.gz',
                    'status' => 'ok',
                ],
                [
                    'compose_project' => 'include-stack',
                    'service' => 'cache',
                    'container_name' => 'cache',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/include-stack/cache.sql.gz',
                    'status' => 'ok',
                ],
                [
                    'compose_project' => 'include-stack',
                    'service' => 'cache',
                    'container_name' => 'cache',
                    'dump_path' => '/outside/dump.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => $snapshotPaths],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "include-stack\0/opt/include-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Include Stack',
                applications: collect([$firstApplication, $secondApplication, $thirdApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services - db volume IS restored (in snapshot), so db dump should NOT be included
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]  // db volume is restored
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-include-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/include-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/include-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/include-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/include-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/include-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'include-stack',
            'workingDir' => '/opt/include-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => $snapshotPaths,
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    // Find the restic restore command in executed commands
    $restoreCommand = null;
    foreach ($executed as $cmd) {
        if (str_contains($cmd, 'restic/restic') && str_contains($cmd, 'restore') && str_contains($cmd, '--target')) {
            $restoreCommand = $cmd;
            break;
        }
    }

    expect($restoreCommand)->not->toBeNull();

    // Extract all --include arguments
    $includes = [];
    preg_match_all('/--include\s+\'([^\']+)\'/', $restoreCommand, $matches);
    foreach ($matches[1] as $include) {
        $includes[] = $include;
    }

    // Assertions:
    // 1. Compose file and .env should use snapshot paths (manifest paths), NOT target-prefixed paths
    expect($includes)->toContain('/var/tmp/stratum/1/1/compose/include-stack/docker-compose.yml')
        ->and($includes)->toContain('/var/tmp/stratum/1/1/compose/include-stack/.env')
        ->and($includes)->not->toContain('/outside/docker-compose.yml')
        ->and($includes)->not->toContain('/outside/.env')
        // Containment: a path sharing a string prefix with a snapshot root but
        // not living beneath it must not be included.
        ->and($includes)->not->toContain('/var/tmp/stratum/1/1/compose-old/docker-compose.yml')
        ->and($includes)->not->toContain('/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/opt/include-stack/docker-compose.yml')
        ->and($includes)->not->toContain('/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/opt/include-stack/.env');

    // 2. DB dump should NOT be included because the db volume IS in snapshot paths
    expect($includes)->not->toContain('/var/tmp/stratum/1/1/dumps/include-stack/db.sql.gz');

    // 2b. A db_dumps entry whose service's data volume is absent from
    // $snapshotPaths MUST have its dump_path included.
    expect($includes)->toContain('/var/tmp/stratum/1/1/dumps/include-stack/cache.sql.gz')
        // Containment: a dump path outside every snapshot root must not be included.
        ->and($includes)->not->toContain('/outside/dump.sql.gz');

    // 3. Docker volume paths should be included (from storage items)
    expect($includes)->toContain('/var/lib/docker/volumes/postgres-data/_data')
        ->and($includes)->toContain('/var/lib/docker/volumes/nginx-cache/_data');

    // 4. No target-prefixed paths at all
    $targetPrefix = '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1';
    foreach ($includes as $include) {
        expect($include)->not->toStartWith($targetPrefix.'/');
    }
});

/*
|--------------------------------------------------------------------------
| Restore safety for stack units (task-770)
|--------------------------------------------------------------------------
*/

it('verifyNext runs the restore-safety check for a Proxmox LXC stack unit when it is the first unit', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Make the server a Proxmox LXC host
    $server->update([
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
    ]);

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack (first unit)
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'name_override' => 'Proxmox Stack',
    ]);

    // Storage items for both apps
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Create a separate storage item for the DiskLayoutAdvisory that is REGENERATABLE/EXCLUDED
    // and whose mount_path is NOT in the snapshot paths (so excludedLeakedIntoRestore = false)
    $advisoryStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-cache',
        'mount_path' => '/var/lib/postgresql/cache',
        'host_path' => '/var/lib/docker/volumes/postgres-cache/_data',
        'docker_volume_name' => 'postgres-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 128 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $advisoryStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Create an ESCALATED DiskLayoutAdvisory for the REGENERATABLE storage item
    // The mount_path (/var/lib/postgresql/cache) is NOT in the snapshot paths
    DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $advisoryStorage->id,
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'proxmox-stack',
                    'working_dir' => '/opt/proxmox-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/proxmox-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/proxmox-stack/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'cache-stack',
                    'working_dir' => '/opt/cache-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/cache-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/cache-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'proxmox-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/proxmox-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
                '/var/lib/docker/volumes/redis-data/_data',
            ]],
        ],
    ]);

    // Create a SECOND stack unit that comes AFTER the first stack.
    $thirdApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/redis:latest',
        'name' => 'cache',
        'container_name' => 'cache',
        'compose_project' => 'cache-stack',
        'compose_working_dir' => '/opt/cache-stack',
        'compose_service' => 'cache',
        'runtime_env' => ['REDIS_PASSWORD=secret'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'cache-stack',
        'compose_working_dir' => '/opt/cache-stack',
        'name_override' => 'Cache Stack',
    ]);

    $thirdStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $thirdApplication->id,
        'name' => 'redis-data',
        'mount_path' => '/data',
        'host_path' => '/var/lib/docker/volumes/redis-data/_data',
        'docker_volume_name' => 'redis-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 256 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $thirdStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 85,
    ]);

    // Mock selector to return two Stack subjects
    $stackKey = "proxmox-stack\0/opt/proxmox-stack";
    $secondStackKey = "cache-stack\0/opt/cache-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Proxmox Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $secondStackKey,
                displayName: 'Cache Stack',
                applications: collect([$thirdApplication]),
                size: 256 * 1024 * 1024,
            ),
        ]));

    // Create fake services that serve both stack units with per-call sequences
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            []
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->twice()
        ->andReturn(
            [
                'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-proxmox-stack',
                'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
                'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
                'services' => [
                    ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                    ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
                ],
                'volumes' => [
                    ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                    ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
                ],
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'postgres',
                        'database' => 'postgres',
                        'user' => 'postgres',
                        'password' => 'secret',
                        'dump_source' => '/restored/dumps/proxmox-stack/db.sql.gz',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
                'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
            ],
            [
                'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-cache-stack',
                'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-2/verification',
                'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-2/verification/compose',
                'services' => [
                    ['name' => 'cache', 'image' => 'redis:latest', 'engine' => null],
                ],
                'volumes' => [
                    ['key' => 'redis-data', 'source' => '/restored/redis-data', 'destination' => '/data'],
                ],
                'databases' => [],
                'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
            ],
        );

    $fakeRestoreTester->shouldReceive('run')
        ->twice()
        ->andReturn(
            [
                'status' => VerificationRunStatus::PASSED,
                'health_check' => 'healthy',
                'rto_seconds' => 45,
                'services' => [
                    'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                    'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                ],
                'error' => null,
                'failure_class' => null,
                'failing_service' => null,
            ],
            [
                'status' => VerificationRunStatus::PASSED,
                'health_check' => 'healthy',
                'rto_seconds' => 20,
                'services' => [
                    'cache' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                ],
                'error' => null,
                'failure_class' => null,
                'failing_service' => null,
            ],
        );

    // Mock StackVerificationProjectInputs for both stacks
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->twice()
        ->andReturn(
            [
                'composeYaml' => [
                    '/restored/opt/proxmox-stack/docker-compose.yml' => 'version: "3"',
                    '/restored/opt/proxmox-stack/.env' => 'VAR=value',
                ],
                'bindMap' => [],
                'images' => [
                    'db' => 'postgres:15',
                    'web' => 'nginx:latest',
                ],
                'volumes' => [
                    ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                    ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
                ],
                'envPath' => '/restored/opt/proxmox-stack/.env',
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'postgres',
                        'database' => 'postgres',
                        'user' => 'postgres',
                        'password' => 'secret',
                        'dump_source' => '/restored/dumps/proxmox-stack/db.sql.gz',
                        'dump_mount' => '/stratum-dumps',
                        'volume_keys' => ['postgres-data'],
                        'volume_declarations' => ['postgres-data' => ['external' => false]],
                    ],
                ],
                'projectName' => 'proxmox-stack',
                'workingDir' => '/opt/proxmox-stack',
            ],
            [
                'composeYaml' => [
                    '/restored/opt/cache-stack/docker-compose.yml' => 'version: "3"',
                    '/restored/opt/cache-stack/.env' => 'VAR=value',
                ],
                'bindMap' => [],
                'images' => [
                    'cache' => 'redis:latest',
                ],
                'volumes' => [
                    ['key' => 'redis-data', 'source' => '/restored/redis-data', 'destination' => '/data'],
                ],
                'envPath' => '/restored/opt/cache-stack/.env',
                'databases' => [],
                'projectName' => 'cache-stack',
                'workingDir' => '/opt/cache-stack',
            ],
        );

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
            '/var/lib/docker/volumes/redis-data/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    $lifecycle = app(VerificationRunLifecycle::class);
    $adopted = $lifecycle->adopt($run);
    expect($adopted)->toBeTrue();

    $run->refresh();

    $runner->prepare($run);
    $run->refresh();

    // First stack unit processes the restore-safety check (first unit of the run).
    $runner->verifyNext($run);
    $run->refresh();

    $safetyAfterFirst = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->count();

    expect($safetyAfterFirst)->toBe(1);

    // Second stack unit must NOT run the restore-safety check again.
    $runner->verifyNext($run);
    $run->refresh();

    $safetyAfterSecond = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->count();

    expect($safetyAfterSecond)->toBe(1);

    if ($run->status === VerificationRunStatus::RUNNING) {
        $runner->finalize($run);
    }

    $run->refresh();

    // Assert: RESTORE_SAFETY run was created exactly ONCE (from the first stack)
    $safetyRuns = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->get();

    expect($safetyRuns)->toHaveCount(1)
        ->and($safetyRuns->first()->status)->toBe(VerificationRunStatus::PASSED)
        ->and($safetyRuns->first()->results['result'])->toBe('pass');

    // Assert: run.results.restore_safety is set once, to 'pass'
    expect($run->results)->toHaveKey('restore_safety')
        ->and($run->results['restore_safety'])->toBe('pass');

    // Assert: both subject units are stacks and both stack rows are persisted PASSED
    $stacks = VerificationRunStack::where('verification_run_id', $run->id)->orderBy('id')->get();

    expect($stacks)->toHaveCount(2)
        ->and($stacks->pluck('stack_key')->all())->toBe([
            hash('sha256', "proxmox-stack\0/opt/proxmox-stack"),
            hash('sha256', "cache-stack\0/opt/cache-stack"),
        ]);

    foreach ($stacks as $stack) {
        expect($stack->status)->toBe(VerificationRunApplicationStatus::PASSED);
    }

    // Verify the DiskLayoutAdvisory was updated to RESTORE_VERIFIED
    $advisory = DiskLayoutAdvisory::where('storage_item_id', $advisoryStorage->id)->first();
    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::RESTORE_VERIFIED)
        ->and($advisory->last_restore_safety_result_id)->toBe($safetyRuns->first()->getKey());
});

it('a PASSED stack with no-healthcheck services in running/exit 0 and exited/exit 0 marks both children PASSED', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'nohc-pass-stack',
        'compose_working_dir' => '/opt/nohc-pass-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'nohc-pass-stack',
        'compose_working_dir' => '/opt/nohc-pass-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'nohc-pass-stack',
        'compose_working_dir' => '/opt/nohc-pass-stack',
        'name_override' => 'NoHC Pass Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'nohc-pass-stack',
                    'working_dir' => '/opt/nohc-pass-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/nohc-pass-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/nohc-pass-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'nohc-pass-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/nohc-pass-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "nohc-pass-stack\0/opt/nohc-pass-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'NoHC Pass Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services with a FAILING result where db has health=starting (not healthy)
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-nohc-pass-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/nohc-pass-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    // Both services have no healthcheck (health = null).
    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => null, 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'exited', 'health' => null, 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/nohc-pass-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/nohc-pass-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/nohc-pass-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/nohc-pass-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'nohc-pass-stack',
            'workingDir' => '/opt/nohc-pass-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Stack row should be PASSED
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "nohc-pass-stack\0/opt/nohc-pass-stack"))
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($stack->health_check)->toBe('healthy')
        ->and($stack->rto_seconds)->toBe(45)
        ->and($stack->failure_class)->toBeNull()
        ->and($stack->error)->toBeNull();

    // Children: both no-healthcheck services pass
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($dbChild->health_check)->toBe('running')
        ->and($dbChild->failure_class)->toBeNull()
        ->and($dbChild->error)->toBeNull();

    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($webChild->health_check)->toBe('exited')
        ->and($webChild->failure_class)->toBeNull()
        ->and($webChild->error)->toBeNull();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);
});

it('a FAILED stack marks the unhealthy healthchecked child FAILED and a no-healthcheck running/exit 0 sibling PASSED', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'nohc-fail-stack',
        'compose_working_dir' => '/opt/nohc-fail-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'nohc-fail-stack',
        'compose_working_dir' => '/opt/nohc-fail-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'nohc-fail-stack',
        'compose_working_dir' => '/opt/nohc-fail-stack',
        'name_override' => 'NoHC Fail Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'nohc-fail-stack',
                    'working_dir' => '/opt/nohc-fail-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/nohc-fail-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/nohc-fail-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'nohc-fail-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/nohc-fail-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "nohc-fail-stack\0/opt/nohc-fail-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'NoHC Fail Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services with a FAILING result where db has health=starting (not healthy)
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-nohc-fail-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/nohc-fail-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    // db is healthchecked but unhealthy; web has no healthcheck and is running/exit 0.
    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::FAILED,
            'health_check' => 'unhealthy',
            'rto_seconds' => 30,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'unhealthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => null, 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => 'service db did not reach healthy state',
            'failure_class' => RestoreTestFailureClass::StackReadiness,
            'failing_service' => 'db',
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/nohc-fail-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/nohc-fail-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/nohc-fail-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/nohc-fail-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'nohc-fail-stack',
            'workingDir' => '/opt/nohc-fail-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Stack row should be FAILED
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "nohc-fail-stack\0/opt/nohc-fail-stack"))
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->failure_class)->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($stack->error)->toContain('service db')
        ->and($stack->health_check)->toBe('unhealthy');

    // Children: db fails with aggregate class/error, web passes
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($dbChild->health_check)->toBe('unhealthy')
        ->and($dbChild->failure_class)->toBe(RestoreTestFailureClass::StackReadiness)
        ->and($dbChild->error)->toContain('service db');

    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($webChild->health_check)->toBe('running')
        ->and($webChild->failure_class)->toBeNull()
        ->and($webChild->error)->toBeNull();

    // Run-level failure summary
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['failure']['class'])->toBe('stack_readiness')
        ->and($run->results['failure']['stack'])->toBe('NoHC Fail Stack')
        ->and($run->results['failure']['service'])->toBe('db')
        ->and($run->results['error'])->toContain('db');
});

it('expands a stack subject to a non-persistent service, verifies both children, and rewrites the non-persistent service bind to its restored path', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // db: PERSISTENT volume owner that drives the stack group and the boot flag
    $firstApplication = $application;
    StorageItem::where('application_id', $firstApplication->id)->delete();
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'image' => 'postgres:15',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'jellyfin-db',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/jellyfin-db/_data',
        'docker_volume_name' => 'jellyfin-db',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    // web: non-PERSISTENT (no classification), non-archived service in the same
    // compose project — expanded into the stack subject by the selector.
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
    ]);

    // web's live bind mount: verification must rewrite it to the restored path.
    $webBind = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'web-config',
        'mount_path' => '/etc/nginx',
        'host_path' => '/etc/nginx',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
        'size_bytes' => 0,
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
        'excluded_at' => null,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'my-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/my-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => [
                'snapshot_id' => 'abc123',
                'paths' => [
                    '/var/tmp/stratum/1/1/compose',
                    '/var/tmp/stratum/1/1/dumps',
                    '/var/lib/docker/volumes/jellyfin-db/_data',
                ],
            ],
        ],
    ]);

    // The real selector runs here: the stack group expands from the single
    // PERSISTENT db application to every non-archived app in the project.
    $selector = new RestoreTestSubjectSelector;

    // Canned executor for the whole stack path: scratch-space probe, sweep,
    // RootTree prepare, restic snapshots + restore, and restored file reads
    // for the real StackVerificationProjectInputs.
    $executed = [];
    $snapshotPaths = [
        '/var/tmp/stratum/1/1/compose',
        '/var/tmp/stratum/1/1/dumps',
        '/etc/nginx',
        '/var/lib/docker/volumes/jellyfin-db/_data',
    ];
    $composeYamlContent = "version: '3.8'\nservices:\n  db:\n    image: postgres:15\n    volumes:\n      - jellyfin-db:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\nvolumes:\n  jellyfin-db: null\n";
    $envContent = "POSTGRES_PASSWORD=secret\nNGINX_PORT=80\n";
    $snapPollCount = 0;
    $restorePollCount = 0;

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeoutSeconds = null) use (
            &$executed,
            $snapshotPaths,
            $composeYamlContent,
            $envContent,
            &$snapPollCount,
            &$restorePollCount,
        ): CommandResult {
            $executed[] = $command;

            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, 'docker run --rm') && str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'cat ')) {
                if (str_contains($command, 'docker-compose.yml')) {
                    return new CommandResult(0, $composeYamlContent);
                }

                if (str_contains($command, '/.env')) {
                    return new CommandResult(0, $envContent);
                }

                return new CommandResult(1, '', 'No such file');
            }

            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return new CommandResult(0, 'snap-container-id');
            }

            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-snap-')) {
                $snapPollCount++;

                return new CommandResult(0, $snapPollCount === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-snap-')) {
                return new CommandResult(0, json_encode([['id' => 'abc123', 'paths' => $snapshotPaths]]));
            }

            if (str_contains($command, 'docker rm -f') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore') && str_contains($command, '--target')) {
                return new CommandResult(0, 'restore-container-id');
            }

            if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-restore-')) {
                $restorePollCount++;

                return new CommandResult(0, $restorePollCount === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
            }

            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-restore-')) {
                return new CommandResult(0, 'restore finished');
            }

            throw new RuntimeException("Unexpected command in stack multi-app test: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    // Fakes: stack project builder (asserts the rewritten bind map), database
    // booter (db volume is restored), stack tester (web exits 1 → stack fails).
    $capturedBindMap = null;
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')->once()->with(
        Mockery::type(Server::class),
        Mockery::type(RestoreTestSubject::class),
        Mockery::on(fn (mixed $runId): bool => is_int($runId)),
        Mockery::on(fn (mixed $restoredRoot): bool => is_string($restoredRoot) && $restoredRoot !== ''),
        Mockery::type('array'),
        Mockery::on(function (array $bindMap) use (&$capturedBindMap): bool {
            $capturedBindMap = $bindMap;

            return true;
        }),
        Mockery::type('array'),
        Mockery::type('array'),
        Mockery::type('string'),
        Mockery::type('array'),
        Mockery::type('string'),
        Mockery::type('string'),
        [],
        [],
        Mockery::type('array'),
    )->andReturn([
        'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-my-stack',
        'deploy_path' => '/deploy',
        'compose_dir' => '/deploy/compose',
        'services' => [
            ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
            ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
        ],
        'binds' => [],
        'volumes' => [],
        'databases' => [],
        'env' => null,
        'error' => null,
    ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->once()->with(
        Mockery::type(Server::class),
        Mockery::type('array'),
        ['db' => true]
    )->andReturn(null);

    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);
    $fakeRestoreTester->shouldReceive('run')->once()->andReturn([
        'status' => VerificationRunStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 30,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            'web' => ['state' => 'exited', 'health' => null, 'exit' => 1, 'exit_code' => 1],
        ],
        'error' => 'service web exited with code 1',
        'failure_class' => RestoreTestFailureClass::ServiceExited,
        'failing_service' => 'web',
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $selector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        new StackVerificationProjectInputs($executor, new StackProjectPlanBuilder(new ComposeInputResolver), new ComposeInputResolver, new ManifestComposeScope),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Stack row: FAILED with the web service's failure class and error.
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->stack_key)->toBe(hash('sha256', "my-stack\0/opt/stack"))
        ->and($stack->display_name)->toBe('My Stack')
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->failure_class)->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($stack->error)->toContain('service web exited with code 1');

    // Two child rows, one per expanded subject application.
    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->orderBy('id')
        ->get();

    expect($children)->toHaveCount(2);

    // db (PERSISTENT) passes.
    $dbChild = $children->firstWhere('application_name', 'db');
    expect($dbChild)->not->toBeNull()
        ->and($dbChild->status)->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($dbChild->health_check)->toBe('healthy')
        ->and($dbChild->failure_class)->toBeNull()
        ->and($dbChild->error)->toBeNull();

    // web (non-PERSISTENT) fails with its own service outcome attributed.
    $webChild = $children->firstWhere('application_name', 'web');
    expect($webChild)->not->toBeNull()
        ->and($webChild->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($webChild->health_check)->toBe('exited')
        ->and($webChild->failure_class)->toBe(RestoreTestFailureClass::ServiceExited)
        ->and($webChild->error)->toContain('service web exited with code 1');

    // The non-persistent service's live bind is rewritten to the restored path.
    $target = '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-'.$stack->getKey();
    expect($capturedBindMap)->toBe(['/etc/nginx' => $target.'/etc/nginx']);

    // Run-level aggregation attributes the failure to the web service.
    expect($run->status)->toBe(VerificationRunStatus::FAILED)
        ->and($run->results['health_check'])->toBe('exited')
        ->and($run->results['error'])->toBe('Failed applications: web')
        ->and($run->results['failure']['class'])->toBe('service_exited')
        ->and($run->results['failure']['stack'])->toBe('My Stack')
        ->and($run->results['failure']['service'])->toBe('web');
});

/*
|--------------------------------------------------------------------------
| Compose staging failure classification — task-796
|--------------------------------------------------------------------------
*/

it('records compose_stage on the stack and every child when project inputs build throws', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    $application->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
    ]);

    $stackKey = "my-stack\0/opt/stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'My Stack',
                applications: collect([$application]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andThrow(new RuntimeException('no manifest compose entry'));

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();
    $stack = VerificationRunStack::where('verification_run_id', $run->id)->first();
    expect($stack)->not->toBeNull()
        ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($stack->failure_class)->toBe(RestoreTestFailureClass::ComposeStage);

    $children = VerificationRunApplication::where('verification_run_id', $run->id)
        ->where('verification_run_stack_id', $stack->id)
        ->get();
    expect($children)->not->toBeEmpty();
    foreach ($children as $child) {
        expect($child->status)->toBe(VerificationRunApplicationStatus::FAILED)
            ->and($child->failure_class)->toBe(RestoreTestFailureClass::ComposeStage);
    }

    expect($run->results['failure']['class'])->toBe('compose_stage')
        ->and($run->results['failure']['hint'])->toBe(RestoreTestFailureClass::ComposeStage->hint());
});
it('a failed-health LXC unit whose advisory item host_path is restored records a PASSED RESTORE_SAFETY run', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Make the server a Proxmox LXC host
    $server->update([
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
    ]);

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack (first unit)
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'proxmox-stack',
        'compose_working_dir' => '/opt/proxmox-stack',
        'name_override' => 'Proxmox Stack',
    ]);

    // Storage items for both apps
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Create a separate storage item for the DiskLayoutAdvisory that is REGENERATABLE/EXCLUDED
    // and whose mount_path is NOT in the snapshot paths (so excludedLeakedIntoRestore = false)
    $advisoryStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-cache',
        'mount_path' => '/var/lib/postgresql/cache',
        'host_path' => '/var/lib/docker/volumes/postgres-cache/_data',
        'docker_volume_name' => 'postgres-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 128 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $advisoryStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Create an ESCALATED DiskLayoutAdvisory for the REGENERATABLE storage item
    // The mount_path (/var/lib/postgresql/cache) is NOT in the snapshot paths
    DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $advisoryStorage->id,
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'proxmox-stack',
                    'working_dir' => '/opt/proxmox-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/proxmox-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/proxmox-stack/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'cache-stack',
                    'working_dir' => '/opt/cache-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/cache-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/cache-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'proxmox-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/proxmox-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
                '/var/lib/docker/volumes/redis-data/_data',
                '/var/lib/docker/volumes/postgres-cache/_data',
            ]],
        ],
    ]);

    // Create a SECOND stack unit that comes AFTER the first stack.
    $thirdApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/redis:latest',
        'name' => 'cache',
        'container_name' => 'cache',
        'compose_project' => 'cache-stack',
        'compose_working_dir' => '/opt/cache-stack',
        'compose_service' => 'cache',
        'runtime_env' => ['REDIS_PASSWORD=secret'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'cache-stack',
        'compose_working_dir' => '/opt/cache-stack',
        'name_override' => 'Cache Stack',
    ]);

    $thirdStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $thirdApplication->id,
        'name' => 'redis-data',
        'mount_path' => '/data',
        'host_path' => '/var/lib/docker/volumes/redis-data/_data',
        'docker_volume_name' => 'redis-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 256 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $thirdStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 85,
    ]);

    // Mock selector to return two Stack subjects
    $stackKey = "proxmox-stack\0/opt/proxmox-stack";
    $secondStackKey = "cache-stack\0/opt/cache-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Proxmox Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $secondStackKey,
                displayName: 'Cache Stack',
                applications: collect([$thirdApplication]),
                size: 256 * 1024 * 1024,
            ),
        ]));

    // Create fake services that serve both stack units with per-call sequences
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            []
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->twice()
        ->andReturn(
            [
                'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-proxmox-stack',
                'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
                'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
                'services' => [
                    ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                    ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
                ],
                'volumes' => [
                    ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                    ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
                ],
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'postgres',
                        'database' => 'postgres',
                        'user' => 'postgres',
                        'password' => 'secret',
                        'dump_source' => '/restored/dumps/proxmox-stack/db.sql.gz',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
                'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
            ],
            [
                'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-cache-stack',
                'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-2/verification',
                'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-2/verification/compose',
                'services' => [
                    ['name' => 'cache', 'image' => 'redis:latest', 'engine' => null],
                ],
                'volumes' => [
                    ['key' => 'redis-data', 'source' => '/restored/redis-data', 'destination' => '/data'],
                ],
                'databases' => [],
                'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
            ],
        );

    $fakeRestoreTester->shouldReceive('run')
        ->twice()
        ->andReturn(
            [
                'status' => VerificationRunStatus::FAILED,
                'health_check' => 'unhealthy',
                'rto_seconds' => 45,
                'services' => [
                    'db' => ['state' => 'running', 'health' => 'unhealthy', 'exit' => 0, 'exit_code' => 0],
                    'web' => ['state' => 'running', 'health' => 'unhealthy', 'exit' => 0, 'exit_code' => 0],
                ],
                'error' => 'unhealthy',
                'failure_class' => null,
                'failing_service' => null,
            ],
            [
                'status' => VerificationRunStatus::FAILED,
                'health_check' => 'unhealthy',
                'rto_seconds' => 20,
                'services' => [
                    'cache' => ['state' => 'running', 'health' => 'unhealthy', 'exit' => 0, 'exit_code' => 0],
                ],
                'error' => null,
                'failure_class' => null,
                'failing_service' => null,
            ],
        );

    // Mock StackVerificationProjectInputs for both stacks
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->twice()
        ->andReturn(
            [
                'composeYaml' => [
                    '/restored/opt/proxmox-stack/docker-compose.yml' => 'version: "3"',
                    '/restored/opt/proxmox-stack/.env' => 'VAR=value',
                ],
                'bindMap' => [],
                'images' => [
                    'db' => 'postgres:15',
                    'web' => 'nginx:latest',
                ],
                'volumes' => [
                    ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                    ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
                ],
                'envPath' => '/restored/opt/proxmox-stack/.env',
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'postgres',
                        'database' => 'postgres',
                        'user' => 'postgres',
                        'password' => 'secret',
                        'dump_source' => '/restored/dumps/proxmox-stack/db.sql.gz',
                        'dump_mount' => '/stratum-dumps',
                        'volume_keys' => ['postgres-data'],
                        'volume_declarations' => ['postgres-data' => ['external' => false]],
                    ],
                ],
                'projectName' => 'proxmox-stack',
                'workingDir' => '/opt/proxmox-stack',
            ],
            [
                'composeYaml' => [
                    '/restored/opt/cache-stack/docker-compose.yml' => 'version: "3"',
                    '/restored/opt/cache-stack/.env' => 'VAR=value',
                ],
                'bindMap' => [],
                'images' => [
                    'cache' => 'redis:latest',
                ],
                'volumes' => [
                    ['key' => 'redis-data', 'source' => '/restored/redis-data', 'destination' => '/data'],
                ],
                'envPath' => '/restored/opt/cache-stack/.env',
                'databases' => [],
                'projectName' => 'cache-stack',
                'workingDir' => '/opt/cache-stack',
            ],
        );

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
            '/var/lib/docker/volumes/redis-data/_data',
            '/var/lib/docker/volumes/postgres-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    // Assert: RESTORE_SAFETY run was created exactly ONCE (from the first stack)
    $safetyRuns = VerificationRun::where('kind', VerificationRunKind::RESTORE_SAFETY)
        ->where('server_id', $server->id)
        ->get();

    expect($safetyRuns)->toHaveCount(1)
        ->and($safetyRuns->first()->status)->toBe(VerificationRunStatus::PASSED)
        ->and($safetyRuns->first()->results['result'])->toBe('pass');

    // Assert: run.results.restore_safety is set once, to 'pass'
    expect($run->results)->toHaveKey('restore_safety')
        ->and($run->results['restore_safety'])->toBe('pass');

    // Verify the DiskLayoutAdvisory was updated to RESTORE_VERIFIED
    $advisory = DiskLayoutAdvisory::where('storage_item_id', $advisoryStorage->id)->first();
    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::RESTORE_VERIFIED)
        ->and($advisory->last_restore_safety_result_id)->toBe($safetyRuns->first()->getKey());
});

/*
|--------------------------------------------------------------------------
| Scope stack restore includes to subject project — task-801
|--------------------------------------------------------------------------
*/

it('scopes stack restore includes to the subject project', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    StorageItem::where('application_id', $application->id)->delete();

    $application->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'foreign-stack',
                    'working_dir' => '/opt/foreign',
                    'files' => ['/var/tmp/stratum/1/1/compose/foreign/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
            ]],
        ],
    ]);

    $stackKey = "my-stack\0/opt/stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'My Stack',
                applications: collect([$application]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')->once()->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-my-stack',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
            ],
            'volumes' => [],
            'databases' => [],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/stack/docker-compose.yml' => 'version: "3"',
            ],
            'bindMap' => [],
            'images' => ['db' => 'postgres:15'],
            'volumes' => [],
            'envPath' => null,
            'databases' => [],
            'projectName' => 'my-stack',
            'workingDir' => '/opt/stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $restoreCmd = collect($executed)->first(function (string $command): bool {
        return str_contains($command, 'restic/restic')
            && str_contains($command, 'restore')
            && str_contains($command, '--target');
    });

    expect($restoreCmd)->toContain("--include '/var/tmp/stratum/1/1/compose/stack/docker-compose.yml'")
        ->and($restoreCmd)->not->toContain("--include '/var/tmp/stratum/1/1/compose/foreign/docker-compose.yml'");
});

it('pins the absent DB volume fallback to the dump (task-811)', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a second application in the same compose project (stack)
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    // Create ComposeStack record
    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'my-stack',
        'compose_working_dir' => '/opt/stack',
        'name_override' => 'My Stack',
    ]);

    // Storage items for both apps
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Update backup manifest with compose files and db_dumps.
    // The DB volume _data path is deliberately ABSENT from the snapshot paths.
    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'my-stack',
                    'working_dir' => '/opt/stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'my-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/my-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "my-stack\0/opt/stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'My Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Create fake services
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => false]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-my-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/my-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'my-stack',
            'workingDir' => '/opt/stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    $restoreCmd = collect($executed)->first(function (string $command): bool {
        return str_contains($command, 'restic/restic')
            && str_contains($command, 'restore')
            && str_contains($command, '--target');
    });

    expect($restoreCmd)->not->toBeNull()
        ->and($restoreCmd)->toContain('/var/tmp/stratum/1/1/dumps/my-stack/db.sql.gz');
});

it('verifyStack threads the inputs droppedBinds into the project builder', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a two-service stack
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'bind-drop-stack',
        'compose_working_dir' => '/opt/bind-drop-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'bind-drop-stack',
        'compose_working_dir' => '/opt/bind-drop-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'bind-drop-stack',
        'compose_working_dir' => '/opt/bind-drop-stack',
        'name_override' => 'Bind Drop Stack',
    ]);

    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'bind-drop-stack',
                    'working_dir' => '/opt/bind-drop-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/bind-drop-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/bind-drop-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'bind-drop-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/bind-drop-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "bind-drop-stack\0/opt/bind-drop-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Bind Drop Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Fake services
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    // The builder must receive the dropped binds list as the trailing argument.
    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type(RestoreTestSubject::class),
            Mockery::type('int'),
            Mockery::type('string'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::any(),
            Mockery::type('array'),
            Mockery::type('string'),
            Mockery::type('string'),
            ['/etc/localtime'],
            [],
            Mockery::type('array'),
        )
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-bind-drop-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/bind-drop-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs returning droppedBinds
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/bind-drop-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/bind-drop-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'droppedBinds' => ['/etc/localtime'],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/bind-drop-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/bind-drop-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'bind-drop-stack',
            'workingDir' => '/opt/bind-drop-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED);
});

it('verifyStack threads the inputs emptyBindMounts into the project builder', function (): void {
    config([
        'verification.health_check_timeout_seconds' => 300,
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();

    // Remove the storage item created by the fixture for this application
    StorageItem::where('application_id', $application->id)->delete();

    // Create a second application in the same compose project (stack)
    $secondApplication = Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'lscr.io/linuxserver/nginx:latest',
        'name' => 'web',
        'container_name' => 'web',
        'compose_project' => 'empty-bind-stack',
        'compose_working_dir' => '/opt/empty-bind-stack',
        'compose_service' => 'web',
        'runtime_env' => ['NGINX_PORT=80'],
    ]);

    $firstApplication = $application;
    $firstApplication->update([
        'name' => 'db',
        'container_name' => 'db',
        'compose_project' => 'empty-bind-stack',
        'compose_working_dir' => '/opt/empty-bind-stack',
        'compose_service' => 'db',
        'runtime_env' => ['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'],
    ]);

    // Create ComposeStack record
    ComposeStack::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'empty-bind-stack',
        'compose_working_dir' => '/opt/empty-bind-stack',
        'name_override' => 'Empty Bind Stack',
    ]);

    // Storage items for both apps
    $dbStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $firstApplication->id,
        'name' => 'postgres-data',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/postgres-data/_data',
        'docker_volume_name' => 'postgres-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 1024,
    ]);

    $webStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $secondApplication->id,
        'name' => 'nginx-cache',
        'mount_path' => '/var/cache/nginx',
        'host_path' => '/var/lib/docker/volumes/nginx-cache/_data',
        'docker_volume_name' => 'nginx-cache',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 512 * 1024 * 1024,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $dbStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $webStorage->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 90,
    ]);

    // Update backup manifest with compose files and db_dumps
    $backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'empty-bind-stack',
                    'working_dir' => '/opt/empty-bind-stack',
                    'files' => ['/var/tmp/stratum/1/1/compose/empty-bind-stack/docker-compose.yml', '/var/tmp/stratum/1/1/compose/empty-bind-stack/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'empty-bind-stack',
                    'service' => 'db',
                    'container_name' => 'db',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/empty-bind-stack/db.sql.gz',
                    'status' => 'ok',
                ],
            ],
            'snapshot' => ['snapshot_id' => 'abc123', 'paths' => [
                '/var/tmp/stratum/1/1/compose',
                '/var/tmp/stratum/1/1/dumps',
                '/var/lib/docker/volumes/postgres-data/_data',
                '/var/lib/docker/volumes/nginx-cache/_data',
            ]],
        ],
    ]);

    // Mock selector to return a Stack subject with both applications
    $stackKey = "empty-bind-stack\0/opt/empty-bind-stack";
    $mockSelector = Mockery::mock(RestoreTestSubjectSelector::class);
    $mockSelector->shouldReceive('selectUnits')
        ->with(Mockery::type(Server::class))
        ->andReturn(collect([
            new RestoreTestSubject(
                kind: RestoreTestSubjectKind::Stack,
                key: $stackKey,
                displayName: 'Empty Bind Stack',
                applications: collect([$firstApplication, $secondApplication]),
                size: 1024 * 1024 * 1024,
            ),
        ]));

    // Capture the emptyBindMounts passed to the builder
    $capturedEmptyBindMounts = null;
    $fakeProjectBuilder = Mockery::mock(StackVerificationProjectBuilderInterface::class);
    $fakeProjectBuilder->shouldReceive('build')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type(RestoreTestSubject::class),
            Mockery::type('int'),
            Mockery::type('string'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::type('array'),
            Mockery::type('string'),
            Mockery::type('array'),
            Mockery::type('string'),
            Mockery::type('string'),
            Mockery::type('array'),
            Mockery::on(function (array $emptyBindMounts) use (&$capturedEmptyBindMounts): bool {
                $capturedEmptyBindMounts = $emptyBindMounts;

                return true;
            }),
            Mockery::type('array'),
        )
        ->andReturn([
            'slug' => 'stratum-verify-'.$server->getKey().'-'.$run->getKey().'-empty-bind-stack',
            'deploy_path' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification',
            'compose_dir' => '/var/tmp/stratum/restores/scratch-test/'.$server->getKey().'/'.$run->getKey().'/stack-1/verification/compose',
            'services' => [
                ['name' => 'db', 'image' => 'postgres:15', 'engine' => 'postgres'],
                ['name' => 'web', 'image' => 'nginx:latest', 'engine' => null],
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/empty-bind-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
            'env' => ['source' => '/restored/.env', 'destination' => '/deploy/compose/.env'],
        ]);

    $fakeDatabaseBooter = Mockery::mock(StackDatabaseBooterInterface::class);
    $fakeDatabaseBooter->shouldReceive('boot')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type('array'),
            ['db' => true]
        )
        ->andReturn(null);
    $fakeRestoreTester = Mockery::mock(StackRestoreTesterInterface::class);

    $fakeRestoreTester->shouldReceive('run')
        ->once()
        ->andReturn([
            'status' => VerificationRunStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 45,
            'services' => [
                'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
                'web' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            ],
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ]);

    // Mock StackVerificationProjectInputs to return emptyBindMounts
    $fakeProjectInputs = Mockery::mock(StackVerificationProjectInputsInterface::class);
    $fakeProjectInputs->shouldReceive('build')
        ->once()
        ->andReturn([
            'composeYaml' => [
                '/restored/opt/empty-bind-stack/docker-compose.yml' => 'version: "3"',
                '/restored/opt/empty-bind-stack/.env' => 'VAR=value',
            ],
            'bindMap' => [],
            'droppedBinds' => [],
            'emptyBindMounts' => ['/etc/empty-dir' => 'bind_a1b2c3d4e5'],
            'images' => [
                'db' => 'postgres:15',
                'web' => 'nginx:latest',
            ],
            'volumes' => [
                ['key' => 'postgres-data', 'source' => '/restored/postgres-data', 'destination' => '/var/lib/postgresql/data'],
                ['key' => 'nginx-cache', 'source' => '/restored/nginx-cache', 'destination' => '/var/cache/nginx'],
            ],
            'envPath' => '/restored/opt/empty-bind-stack/.env',
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'postgres',
                    'user' => 'postgres',
                    'password' => 'secret',
                    'dump_source' => '/restored/dumps/empty-bind-stack/db.sql.gz',
                    'dump_mount' => '/stratum-dumps',
                    'volume_keys' => ['postgres-data'],
                    'volume_declarations' => ['postgres-data' => ['external' => false]],
                ],
            ],
            'projectName' => 'empty-bind-stack',
            'workingDir' => '/opt/empty-bind-stack',
        ]);

    $executed = [];
    $executor = jobCannedRestoreTestExecutor($server, $executed, [
        'snapshot_paths' => [
            '/var/tmp/stratum/1/1/compose',
            '/var/tmp/stratum/1/1/dumps',
            '/var/lib/docker/volumes/postgres-data/_data',
            '/var/lib/docker/volumes/nginx-cache/_data',
        ],
    ]);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, recordingRootTreeForTest($executor)),
        new RestoreTreeRetention($executor, recordingRootTreeForTest($executor)),
        app(AuditLogger::class),
        makeCalculator(),
        $mockSelector,
        null,
        new ExecutionAlerts,
        $fakeProjectBuilder,
        $fakeDatabaseBooter,
        $fakeRestoreTester,
        $fakeProjectInputs,
        rootTree: recordingRootTreeForTest($executor),
    );

    runShippedRestoreTest($runner, $run);

    // Assert that emptyBindMounts was threaded through to the builder
    expect($capturedEmptyBindMounts)->toBe(['/etc/empty-dir' => 'bind_a1b2c3d4e5']);
});
