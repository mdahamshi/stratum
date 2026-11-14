<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Jobs\RunRestoreJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Restore\StaleInFlightRestoreReaper;
use App\Services\Shared\RootTree;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();

    $this->source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $this->restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $this->actingAs($this->user);
});

test('an operator can cancel a QUEUED migration before its job starts', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $this->restore->id);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($this->restore->completed_at)->not->toBeNull();

    $log = AuditLog::where('action', AuditAction::RESTORE_RUN->value)
        ->where('resource_id', $this->restore->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->resource_label)->toContain('canceled by operator');

    Queue::assertNotPushed(RunRestoreJob::class);
});

test('canceling a RUNNING migration aborts the poll loop and tears the tree down', function (): void {
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Cancel Target',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repo = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repo->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    $executed = [];
    $before = function ($command) use ($restore): ?CommandResult {
        if (str_contains($command, 'docker inspect') && str_contains($command, 'stratum-restic-restore-')) {
            static $n = 0;
            $n++;
            if ($n === 1) {
                $restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);
            }
        }

        return null;
    };

    [$runnerExecutor] = cannedRestoreExecutor($target, ['/srv/jellyfin'], $executed, [], $before);

    [$rootTree, $recording] = recordingRootTree($runnerExecutor);

    $runner = new RestoreRunner(
        $runnerExecutor,
        new ResticRepository,
        new ResticWrapper($runnerExecutor),
        new RestoreTreeRetention($runnerExecutor, $rootTree),
        app(AuditLogger::class),
        new ExecutionAlerts,
        $rootTree,
    );

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->once()->andReturn(0);

    $job = new RunRestoreJob($restore->id);
    $job->handle($runner, $reaper);

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->error)->toBeNull();

    expect(Deployment::count())->toBe(0);

    $removes = array_values(array_filter($recording->rootTreeCalls, fn ($c) => $c['method'] === 'remove'));
    expect(count($removes))->toBeGreaterThan(0);
});

test('a canceled restore job run is skipped', function (): void {
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    Log::shouldReceive('warning')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')->never();

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->never();

    $job = new RunRestoreJob($this->restore->id);
    $job->handle($runner, $reaper);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($this->restore->completed_at)->not->toBeNull()
        ->and($this->restore->error)->toBeNull();
});

test('a non-owner cannot cancel', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($otherUser);

    $component = Livewire::test('pages::servers.migrate', ['server' => $otherServer]);

    $instance = $component->instance();

    // Mutating action surfaces 403 (not a silent close) per docs/ui-foundations.md § Authorization.
    $component->call('cancelMigration', $this->restore->id)->assertForbidden();

    expect(fn () => $instance->cancelMigration($this->restore->id, app(AuditLogger::class)))
        ->toThrow(AuthorizationException::class);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::QUEUED);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $this->restore->id,
    ]);
});

test('a user owning the source but not the target cannot cancel', function (): void {
    $otherUser = User::factory()->create();
    $foreignTarget = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Target Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $foreignTarget->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    // Acting as the source owner: source leg passes, target leg rejects.
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $instance = $component->instance();

    // Mutating action surfaces 403 (not a silent close) per docs/ui-foundations.md § Authorization.
    $component->call('cancelMigration', $restore->id)->assertForbidden();

    expect(fn () => $instance->cancelMigration($restore->id, app(AuditLogger::class)))
        ->toThrow(AuthorizationException::class);

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::QUEUED);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $restore->id,
    ]);
});

test('confirmCancelMigration with a foreign restore id sets the id but the computed returns null', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($otherUser);

    $component = Livewire::test('pages::servers.migrate', ['server' => $otherServer]);

    $component->call('confirmCancelMigration', $this->restore->id);

    expect($component->get('cancelingRestoreId'))->toBe($this->restore->id)
        ->and($component->get('showCancelModal'))->toBeTrue();

    expect($component->instance()->cancelingRestore)->toBeNull();

    $component->assertDontSee('#'.$this->restore->id);
});

test('the canceled badge renders', function (): void {
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('Canceled');
});
test('canceling during the fresh-mode backup aborts it, fails the backup row with the cancel note, and cancels the restore', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $this->source->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'db_dumps' => [],
            'snapshot' => null,
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $executed = [];
    [$cannedExecutor] = cannedBackupExecutor($this->source, $executed, [], false);

    $flippingExecutor = new class($cannedExecutor, $restore) implements ServerExecutor
    {
        private bool $flipped = false;

        public function __construct(
            private ServerExecutor $inner,
            private Restore $restore,
        ) {}

        public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
        {
            if (! $this->flipped
                && str_contains($command, 'docker inspect --format')
                && str_contains($command, 'stratum-restic-')
                && ! str_contains($command, 'stratum-restic-init-')
                && ! str_contains($command, 'stratum-restic-snap-')
                && ! str_contains($command, 'stratum-restic-stats-')) {
                $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);
                $this->flipped = true;
            }

            return $this->inner->execute($server, $command, $timeoutSeconds);
        }

        public function disconnect(Server $server): void
        {
            $this->inner->disconnect($server);
        }
    };

    $rootTree = new RootTree($flippingExecutor);
    $runner = new BackupRunner(
        $flippingExecutor,
        new ResticRepository,
        new DatabaseDumpEngine($flippingExecutor),
        new ComposeStagingEngine($flippingExecutor),
        new ResticWrapper($flippingExecutor),
        app(AuditLogger::class),
        rootTree: $rootTree,
    );

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    $backup->refresh();
    $restore->refresh();

    expect($backup->status)->toBe(BackupStatus::FAILED)
        ->and(json_encode($backup->manifest))->toContain('canceled')
        ->and($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->error)->toBeNull();

    Queue::assertNotPushed(RunRestoreJob::class);
    expect(Deployment::count())->toBe(0);
});

test('a genuine backup failure still fails the restore (the cancel distinction holds)', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $this->source->id,
        'path' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'db_dumps' => [],
            'snapshot' => null,
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('destination connection refused'));

    Log::shouldReceive('error')
        ->once()
        ->with(Mockery::type('string'), Mockery::type('array'));

    try {
        (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('destination connection refused');
    }

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->fresh()->error)->toContain('destination connection refused');

    Queue::assertNotPushed(RunRestoreJob::class);
});

test('the reaper does not touch a CANCELED restore row', function (): void {
    config(['restore.reap_threshold_seconds' => 2, 'backup.max_run_seconds' => 10]);

    $server = Server::factory()->create();

    $completedAt = now()->subHour();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
        'status' => RestoreStatus::CANCELED,
        'completed_at' => $completedAt,
    ]);
    $restore->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();

    $reaped = app(StaleInFlightRestoreReaper::class)->reap($server);

    $restore->refresh();

    expect($reaped)->toBe(0)
        ->and($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->completed_at->getTimestamp())->toBe($completedAt->getTimestamp());
});

test('a QUEUED migration row renders the Cancel action', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
});

test('a RUNNING migration row renders the Cancel action', function (): void {
    $this->restore->update(['status' => RestoreStatus::RUNNING]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
});

test('terminal rows do not render the Cancel action', function (): void {
    foreach ([RestoreStatus::COMPLETED, RestoreStatus::FAILED, RestoreStatus::CANCELED] as $status) {
        $this->restore->update(['status' => $status]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->set('targetServerId', $this->target->id);

        $component->assertDontSee('data-test="cancel-migration-'.$this->restore->id.'"', escape: false);
    }
});

test('the confirm path wires the modal and the action cancels', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('confirmCancelMigration', $this->restore->id);

    expect($component->get('showCancelModal'))->toBeTrue()
        ->and($component->get('cancelingRestoreId'))->toBe($this->restore->id);

    $component->call('cancelMigration', $this->restore->id);

    $this->restore->refresh();

    expect($this->restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($component->get('showCancelModal'))->toBeFalse();

    $this->assertDatabaseHas('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $this->restore->id,
        'result' => AuditResult::FAILURE->value,
    ]);
});

test('the modal copy states the consequence truthfully', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('confirmCancelMigration', $this->restore->id);

    $component->assertSee('Cancel migration?')
        ->assertSee('Canceling stops the migration, keeps the record, and removes any partial copied data.');
});

test('a touched QUEUED restore row survives RunRestoreJob reap and the restore proceeds', function (): void {
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Touched Target',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repo = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repo->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $target->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    // Created ~3h ago (past the 7200s reap threshold) but touched recently,
    // as the cancel-aware backup proxy leaves a live migration's row.
    $restore->forceFill(['created_at' => now()->subHours(3)])->saveQuietly();
    $restore->touch();

    $executed = [];
    [$runnerExecutor] = cannedRestoreExecutor($target, ['/srv/jellyfin'], $executed);

    [$rootTree, $recording] = recordingRootTree($runnerExecutor);

    $runner = new RestoreRunner(
        $runnerExecutor,
        new ResticRepository,
        new ResticWrapper($runnerExecutor),
        new RestoreTreeRetention($runnerExecutor, $rootTree),
        app(AuditLogger::class),
        new ExecutionAlerts,
        $rootTree,
    );

    $reaper = app(StaleInFlightRestoreReaper::class);

    $job = new RunRestoreJob($restore->id);
    $job->handle($runner, $reaper);

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::COMPLETED);
});

test('(task-934 i) canceling a QUEUED fresh-mode migration cancels the sibling backup row and frees a subsequent confirm', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);
    $this->source->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'plan_id' => $plan->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $restore->id);

    $restore->refresh();
    $backup->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($restore->completed_at)->not->toBeNull()
        ->and($backup->status)->toBe(BackupStatus::CANCELED)
        ->and($backup->completed_at)->not->toBeNull()
        ->and(json_encode($backup->manifest))->toContain('canceled');

    $this->assertDatabaseHas('audit_logs', [
        'action' => AuditAction::BACKUP_RUN->value,
        'resource_id' => $backup->id,
        'result' => AuditResult::FAILURE->value,
    ]);

    // Subsequent fresh-mode confirm must succeed (dispatch, no ghost refusal).
    Queue::fake();
    $component2 = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    Queue::assertPushed(RunMigrationJob::class);
    $component2->assertNotDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && str_contains((string) ($params['slots']['text'] ?? ''), 'QUEUED or RUNNING backup already exists');
    });
});

test('(task-934 ii) canceling a RUNNING migration does not touch its backup row', function (): void {
    Queue::fake();

    // Free the unique (target_server_id) slot occupied by the beforeEach row.
    $this->restore->update(['status' => RestoreStatus::CANCELED, 'completed_at' => now()]);

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->source, $destination);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::RUNNING,
        'snapshot_id' => 'snap123',
        'started_at' => now()->subMinutes(2),
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'restore_databases' => true,
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $restore->id);

    $restore->refresh();
    $backup->refresh();

    expect($restore->status)->toBe(RestoreStatus::CANCELED)
        ->and($backup->status)->toBe(BackupStatus::RUNNING);
});

test('canceling a COMPLETED restore produces warning toast, closes modal, no audit, status untouched', function (): void {
    $completedRestore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', $completedRestore->id);

    // Warning toast should appear
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'warning'
            && str_contains((string) ($params['slots']['text'] ?? ''), 'no longer cancelable');
    });

    // Modal should close
    expect($component->get('showCancelModal'))->toBeFalse();

    // No audit row recorded
    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => $completedRestore->id,
    ]);

    // Status remains COMPLETED
    $completedRestore->refresh();
    expect($completedRestore->status)->toBe(RestoreStatus::COMPLETED);
});

test('canceling a non-existent restore id closes modal silently, no audit', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('cancelMigration', 999999); // Non-existent ID

    // No toast should appear (silent close)
    $component->assertNotDispatched('toast-show');

    // Modal should close
    expect($component->get('showCancelModal'))->toBeFalse();

    // No audit row recorded
    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::RESTORE_RUN->value,
        'resource_id' => 999999,
    ]);
});
