<?php

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\DataNature;
use App\Enums\DeploymentStatus;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Jobs\RunRestoreJob;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticRepository;
use App\Support\ByteSize;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
    ]);

    $this->source->update(['preferred_backup_destination_id' => $this->destination->id]);

    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $this->storageItem1 = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'App Data',
        'mount_path' => '/var/lib/app',
        'size_bytes' => 1024 * 1024 * 500, // 500 MB
    ]);

    $this->storageItem2 = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Config',
        'mount_path' => '/etc/app',
        'size_bytes' => 1024 * 1024 * 50, // 50 MB
    ]);

    $this->storageItem3 = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Cache',
        'mount_path' => '/var/cache/app',
        'size_bytes' => 1024 * 1024 * 100, // 100 MB
    ]);

    $this->planItem1 = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem1->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $this->planItem2 = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem2->id,
        'policy' => Policy::REVIEW,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 50,
    ]);

    $this->planItem3 = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem3->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $this->dbApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'PostgreSQL',
        'image' => 'postgres:16',
        'container_name' => 'pg-main',
    ]);

    $this->actingAs($this->user);
});

test('non-owner HTTP 403', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);

    $this->actingAs($this->user)
        ->get(route('servers.migrate', $otherServer))
        ->assertForbidden();
});

test('target options exclude foreign servers', function (): void {
    $otherUser = User::factory()->create();
    Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee('Target Server')
        ->assertDontSee('Foreign Server');
});

test('target options exclude non-CONNECTED servers', function (): void {
    Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Disconnected Server',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee('Target Server')
        ->assertDontSee('Disconnected Server');
});

test('target options exclude the source server itself', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Source server should not be in the target servers computed property
    expect($component->get('targetServers')->pluck('id'))->not->toContain($this->source->id);

    // And the source server name should not appear as a select option
    $component->assertDontSee('value="'.$this->source->id.'"');
});

test('review shows included items with sizes and total', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('/var/lib/app')
        ->assertSee('/etc/app')
        ->assertSee('Required')
        ->assertSee('Review')
        ->assertSee('500 MB')
        ->assertSee('50 MB')
        ->assertSee('Total')
        ->assertSee('550 MB')
        ->assertDontSee('max-w-7xl');
});

test('review shows database Application rows', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('PostgreSQL')
        ->assertSee('postgres:16')
        ->assertSee('pg-main')
        ->assertSee('Databases')
        ->assertSee('pg_dump/mysqldump');
});

test('review shows disabled excluded row', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('/var/cache/app')
        ->assertSee('Excluded')
        ->assertSee('100 MB')
        ->assertSee('Never copied — excluded data is not moved')
        ->assertDontSee('</x-flux:table.columns', escape: false);
});

test('callout renders when no plan yet', function (): void {
    $noPlanSource = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    Livewire::test('pages::servers.migrate', ['server' => $noPlanSource])
        ->assertSee('No backup plan yet')
        ->assertSee('Scan the server first');
});

test('callout renders when plan not finalized', function (): void {
    $this->plan->update(['finalized_at' => null]);

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->assertSee('Backup plan not finalized')
        ->assertSee('Finalize the backup plan');
});

test('callout renders when no preferred destination', function (): void {
    $this->source->update(['preferred_backup_destination_id' => null]);

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->assertSee('No preferred backup destination')
        ->assertSee('Set a preferred backup destination');
});

test('callout renders when no eligible target', function (): void {
    $this->target->delete();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->assertSee('No eligible target hosts')
        ->assertSee('Add another server');
});

test('confirm dispatches RunMigrationJob with Queue::fake, toasts success, and resets', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId !== null
            && $job->restoreId !== null;
    });

    expect($component->get('targetServerId'))->toBeNull()
        ->and($component->get('showConfirmModal'))->toBeFalse();

    // Assert audit log entry
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'resource_label' => "{$this->source->name} → {$this->target->name}",
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm blocked by RUNNING backup on source/destination', function (): void {
    Queue::fake();

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A RUNNING backup already exists for this source and its destination';
    });

    Queue::assertNotPushed(RunMigrationJob::class);

    // Assert audit log entry for failed migration
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'resource_label' => "{$this->source->name} → {$this->target->name}",
        'result' => AuditResult::FAILURE->value,
    ]);

    // Assert NO SUCCESS row exists for this failed attempt
    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm refuses when a QUEUED backup competitor already exists for the source and destination and creates no rows', function (): void {
    Queue::fake();

    // Same (server, destination) repository the provisioner resolves, so the
    // guard finds it rather than provisioning a second repository.
    $repository = backup_repository_for($this->source, $this->destination);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
    ]);

    $backupCountBefore = Backup::count();
    $restoreCountBefore = Restore::count();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A QUEUED or RUNNING backup already exists for this source and destination';
    });

    Queue::assertNotPushed(RunMigrationJob::class);

    expect(Backup::count())->toBe($backupCountBefore)
        ->and(Restore::count())->toBe($restoreCountBefore);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::FAILURE->value,
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm reaps a stranded QUEUED backup row past the threshold and dispatches (fresh mode)', function (): void {
    Queue::fake();

    config([
        'backup.reap_threshold_seconds' => 1,
        'backup.max_run_seconds' => 10,
    ]);

    $repository = backup_repository_for($this->source, $this->destination);

    $stranded = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
    ]);
    $stranded->forceFill(['created_at' => now()->subSeconds(5)])->saveQuietly();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });

    Queue::assertPushed(RunMigrationJob::class);

    expect($stranded->fresh()->status)->toBe(BackupStatus::FAILED);
});

test('confirm blocked by QUEUED restore executing on target', function (): void {
    Queue::fake();

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A QUEUED or RUNNING restore already exists executing on the target';
    });

    Queue::assertNotPushed(RunMigrationJob::class);

    // Assert audit log entry for failed migration
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'resource_label' => "{$this->source->name} → {$this->target->name}",
        'result' => AuditResult::FAILURE->value,
    ]);

    // Assert NO SUCCESS row exists for this failed attempt
    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm blocked by RUNNING restore executing on target', function (): void {
    Queue::fake();

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A QUEUED or RUNNING restore already exists executing on the target';
    });

    Queue::assertNotPushed(RunMigrationJob::class);

    // Assert audit log entry for failed migration
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'resource_label' => "{$this->source->name} → {$this->target->name}",
        'result' => AuditResult::FAILURE->value,
    ]);

    // Assert NO SUCCESS row exists for this failed attempt
    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm reaps a stranded RUNNING restore row past the threshold and dispatches', function (): void {
    Queue::fake();

    config([
        'restore.reap_threshold_seconds' => 1,
        'backup.max_run_seconds' => 10,
    ]);

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $strandedRestore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
    ]);
    $strandedRestore->forceFill(['updated_at' => now()->subSeconds(5)])->saveQuietly();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });

    Queue::assertPushed(RunMigrationJob::class);

    expect($strandedRestore->fresh()->status)->toBe(RestoreStatus::FAILED);
});

test('recent migrations render with status and target name', function (): void {
    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee("#{$restore->id} · backup #{$existingBackup->id}")
        ->assertSee('Completed')
        ->assertSee('Target Server')
        ->assertSee('/var/tmp/stratum/restores/1/1');
});

test('recent migration row renders source->target, progress, and link for running restore', function (): void {
    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'started_at' => now()->subMinutes(1),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee('Source Server -> Target Server', escape: false)
        ->assertSee('50%')
        ->assertSee('1 KB')
        ->assertSee('2 KB')
        ->assertSee(route('restores.create', ['restore' => $restore->id]));
});

test('target select with searchable and data-test attribute', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee('migrate-target-select', escape: false);
});

test('open confirm button has data-test attribute', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('open-migrate-confirm', escape: false);
});

test('confirm button in modal has data-test attribute', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('showConfirmModal', true);

    $component->assertSee('confirm-migration', escape: false);
});
test('COMPLETED migration row shows compose downloads and relaunch command', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum', 'backup.poll_interval_ms' => 1, 'backup.max_run_seconds' => 10, 'restore.browse_max_output_bytes' => 2097152]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n";

    StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'host_path' => '/data/app',
    ]);

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'restore_persistent' => true,
    ]);

    $application = Application::factory()->create([
        'server_id' => $this->source->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $application->id,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'included' => true,
    ]);
    $existingBackup->update(['plan_id' => $plan->id]);

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, ['dump_logs_by_path' => ['docker-compose.yml' => $composeYaml, '.env' => 'APP_KEY=base64:secret']]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertSee('data-test="compose-downloads"', escape: false)
        ->assertSee('data-test="download-compose"', escape: false)
        ->assertSee('data-test="download-env"', escape: false)
        ->assertSee('Relaunch command')
        ->assertSee('data-test="copy-relaunch-command"', escape: false);

    $component->call('downloadCompose', $restore->id, 'web', 'docker-compose.yml');
    $component->assertFileDownloaded('web-docker-compose.yml');
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('/var/tmp/stratum/restores/1/1/data/app:/var/www');

    $component->call('downloadEnv', $restore->id, 'web');
    $component->assertFileDownloaded('web.env');
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('APP_KEY=base64:secret');

    $otherUser = User::factory()->create();
    $this->actingAs($otherUser);
    $component->call('downloadCompose', $restore->id, 'web', 'docker-compose.yml')->assertStatus(403);
});

test('default sourceMode is fresh and the page renders no data-test="migrate-backup-select"', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);
    expect($component->get('sourceMode'))->toBe('fresh');
    $component->assertDontSee('data-test="migrate-backup-select"', escape: false);
});

test('setting sourceMode=backup renders backup select with exactly source COMPLETED+snapshot backups across destinations, newest first, excludes foreign-user, non-COMPLETED and snapshot-less rows', function (): void {
    $otherUser = User::factory()->create();
    $otherDest = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $foreignBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $otherDest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 's1',
        'completed_at' => now()->subDays(1),
    ]);

    $destA = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $destB = BackupDestination::factory()->create(['user_id' => $this->user->id]);

    $b1 = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $destA)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-a',
        'completed_at' => now()->subHours(2),
    ]);
    $b2 = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $destB)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-b',
        'completed_at' => now()->subHour(),
    ]);
    // non-completed
    $runningBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $destA)->id,
        'status' => BackupStatus::RUNNING,
        'snapshot_id' => 'snap-c',
    ]);
    // snapshot-less
    $snapshotlessBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $destA)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    $component->assertSee('data-test="migrate-backup-select"', escape: false);
    // newest first - b2 should appear before b1
    $component->assertSeeInOrder(["#{$b2->id}", "#{$b1->id}"]);
    $component->assertDontSee("#{$foreignBackup->id}")
        ->assertDontSee("#{$runningBackup->id}")
        ->assertDontSee("#{$snapshotlessBackup->id}");
});

test('51-backup cap test: 51 completed backups exist for the source, the select offers the newest 50 and omits the oldest id', function (): void {
    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backups = collect();
    for ($i = 0; $i < 51; $i++) {
        $backups->push(Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => backup_repository_for($this->source, $dest)->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => "snap-{$i}",
            'completed_at' => now()->subMinutes($i),
        ]));
    }
    $oldestById = $backups->first();
    $newestById = $backups->last();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    $component->assertSee("#{$newestById->id}");
    $component->assertDontSee("#{$oldestById->id}");
});

test('backup mode with zero completed backups renders data-test="callout-no-backups"; calling confirmMigration with a target but no backup pushes no RunMigrationJob and dispatches the error toast \'Select a completed backup\'', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="callout-no-backups"', escape: false);

    $component->call('confirmMigration');
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'Select a completed backup';
    });
    Queue::assertNotPushed(RunMigrationJob::class);
});

test('backup mode with selected target+backup dispatches RunMigrationJob with sourceServerId, targetServerId and backupId=the selected id; the audit_logs SUCCESS row context carries source_mode=\'backup\' and backup_id; the success toast names the backup id', function (): void {
    Queue::fake();

    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-b',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params) use ($backup): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === "Migration started from backup #{$backup->id} — data lands in a fresh folder on the target, source stays untouched";
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) use ($backup) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId === $backup->id;
    });

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);

    $log = AuditLog::where('action', AuditAction::MIGRATION_RUN->value)->where('resource_id', $this->source->id)->latest()->first();
    expect($log->context['source_mode'] ?? null)->toBe('backup');
    expect($log->context['backup_id'] ?? null)->toBe($backup->id);
});

test('fresh mode dispatches with the pre-created backupId and restoreId and keeps the existing success toast + audit row', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'fresh')
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId !== null
            && $job->restoreId !== null;
    });

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('in backup mode a RUNNING backup row does not refuse the migration, while a QUEUED/RUNNING restore on the target still refuses with the existing message', function (): void {
    Queue::fake();

    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-b',
    ]);

    // RUNNING backup on source should not block in backup mode
    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });
    Queue::assertPushed(RunMigrationJob::class);

    // Now test restore blocking still applies. The confirm above pre-created a
    // QUEUED restore on this target; complete it so the fixture below can
    // insert the blocking one without tripping the partial unique index.
    Restore::query()
        ->where('target_server_id', $this->target->id)
        ->where('status', RestoreStatus::QUEUED)
        ->update(['status' => RestoreStatus::COMPLETED, 'completed_at' => now()]);

    Queue::fake();
    $restoreBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-r',
    ]);
    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $restoreBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $component2 = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->call('confirmMigration');

    $component2->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A QUEUED or RUNNING restore already exists executing on the target';
    });
    Queue::assertNotPushed(RunMigrationJob::class);
});

test('backup mode renders none of callout-no-plan, callout-plan-not-finalized, callout-no-destination even when the source has no finalized plan and no preferred destination', function () {
    $this->plan->update(['finalized_at' => null]);
    $this->source->update(['preferred_backup_destination_id' => null]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    $component->assertDontSee('data-test="callout-no-plan"', escape: false)
        ->assertDontSee('data-test="callout-plan-not-finalized"', escape: false)
        ->assertDontSee('data-test="callout-no-destination"', escape: false);
});

test('backup preview renders manifest-sourced contents and hides latest plan items', function (): void {
    $snapshotId = str_repeat('a', 64);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => $snapshotId,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => $snapshotId,
                'stored_bytes' => 1234,
            ],
            'db_dumps' => [
                ['status' => 'ok', 'engine' => 'postgres', 'slug' => 'main'],
                ['status' => 'ok', 'engine' => 'mysql', 'slug' => 'wordpress'],
                ['status' => 'failed', 'engine' => 'mariadb', 'slug' => 'legacy'],
            ],
            'compose_files' => [
                ['project' => 'web', 'working_dir' => '/opt/web', 'files' => ['/opt/web/docker-compose.yml']],
                ['project' => 'api', 'working_dir' => '/opt/api', 'files' => ['/opt/api/compose.yaml']],
            ],
        ],
    ]);

    config(['application_naming.words' => ['sunshine']]);
    foreach ([
        ['compose_project' => 'web', 'slug' => 'web'],
        ['compose_project' => 'api', 'slug' => 'api'],
    ] as $pair) {
        Application::factory()->create([
            'server_id' => $this->source->id,
            'compose_project' => $pair['compose_project'],
            'slug' => $pair['slug'],
            'image' => $pair['slug'].':latest',
            'container_name' => $pair['compose_project'].'-1',
            'compose_working_dir' => '/srv/'.$pair['slug'],
            'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
        ]);
    }

    $planOnlyStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'mount_path' => '/var/lib/plan-only',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $planOnlyStorage->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', false);

    $component->assertSee('data-test="backup-preview"', escape: false)
        ->assertSee("Backup #{$backup->id}")
        ->assertSee($this->destination->name)
        ->assertSee('2 ready')
        ->assertSee('1 failed')
        ->assertSee('web')
        ->assertSee('api')
        ->assertSee(ByteSize::from(1234)->toNullableHuman())
        ->assertSee('Data lands in a fresh folder on the target; named docker volumes and database imports stay manual.')
        ->assertDontSee('/var/lib/plan-only');
});

test('legacy backup with null manifest renders backup preview with dashes and zero counts', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-legacy',
        'completed_at' => now(),
        'manifest' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', false);

    $component->assertSee('data-test="backup-preview"', escape: false)
        ->assertSee("Backup #{$backup->id}")
        ->assertSee('Snapshot —')
        ->assertSee('stored —')
        ->assertSee('Databases: 0 ready, 0 failed, 0 skipped')
        ->assertSee('No compose files in this backup.')
        ->assertSee('Data lands in a fresh folder on the target; named docker volumes and database imports stay manual.');
});

test('confirm modal names the backup in backup mode and keeps the fresh-mode sentence', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-modal',
    ]);

    $backupComponent = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('showConfirmModal', true);

    $backupComponent->assertSee("Backup #{$backup->id} will be restored onto {$this->target->name}.")
        ->assertDontSee('preferred destination');

    $freshComponent = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('showConfirmModal', true);

    $freshComponent->assertSee('will be backed up to its preferred destination and restored onto');
});

test('clearing backupId in backup mode renders page with selectedBackup null and confirmBlocked true, dispatches no RunMigrationJob', function (): void {
    Queue::fake();

    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-clear',
    ]);

    // Start with a valid backup selected
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id);

    // Verify backup is selected
    expect($component->get('selectedBackup'))->not->toBeNull();
    expect($component->get('confirmBlocked'))->toBeFalse();

    // Now clear the backupId by setting it to '' (empty string, as flux:select does)
    $component->set('backupId', '');

    // Page should render without error
    $component->assertOk();

    // selectedBackup should be null
    expect($component->get('selectedBackup'))->toBeNull();

    // confirmBlocked should be true (no backup selected)
    expect($component->get('confirmBlocked'))->toBeTrue();

    // No RunMigrationJob should be dispatched
    Queue::assertNotPushed(RunMigrationJob::class);
});

test('purged repository: backup completed before purge is not offered in availableBackups', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-before-purge',
        'completed_at' => now()->subDays(2),
    ]);

    $repository = $backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    // The purged backup should not appear in the backup select
    $component->assertDontSee('#'.$backup->id, escape: false);
});

test('purged repository: backup completed after purge IS offered in availableBackups', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-after-purge',
        'completed_at' => now()->subHour(),
    ]);

    $repository = $backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    // The post-purge backup should appear in the backup select
    $component->assertSee('#'.$backup->id, escape: false);
});

test('pruned backup is not offered in the migration picker', function (): void {
    $prunedBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    // The pruned backup must not surface as a migration source
    $component->assertDontSee('#'.$prunedBackup->id, escape: false);
});

test('a later completed unpruned backup is still offered in the migration picker after a prune', function (): void {
    $prunedBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
        'completed_at' => now()->subHours(2),
    ]);

    $unprunedBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-unpruned',
        'pruned_at' => null,
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup');

    $component->assertDontSee('#'.$prunedBackup->id, escape: false)
        ->assertSee('#'.$unprunedBackup->id, escape: false);
});

test('the migrate tables render as horizontally scrollable regions', function (): void {
    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $html = $component->html();

    assertScrollRegion($html, 'Persistent volumes', 'min-w-[40rem]');
    assertScrollRegion($html, 'Databases', 'min-w-[40rem]');
    assertScrollRegion($html, 'Excluded items', 'min-w-[40rem]');
});

test('recent migrations deploy path renders wrapped not truncated', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum', 'backup.poll_interval_ms' => 1, 'backup.max_run_seconds' => 10, 'restore.browse_max_output_bytes' => 2097152]);

    $composeYaml = 'services:
  web:
    image: nginx
    volumes:
      - /data/app:/var/www
';

    StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'app_data',
        'mount_path' => '/data/app',
        'size_bytes' => 1024,
    ]);

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $existingBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'progress_percent' => 100,
        'started_at' => now()->subMinutes(5),
        'completed_at' => now()->subMinutes(1),
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'myproject',
        'status' => DeploymentStatus::SUCCEEDED,
        'deploy_path' => '/opt/stratum/deploy/very/long/deploy/path/that/should/be/truncated/on/mobile',
        'started_at' => now()->subMinutes(2),
        'completed_at' => now()->subMinute(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The recent-migration detail row must wrap its own deploy path (not truncate),
    // per docs/ui-foundations.md §135-148: wrap diagnostics.
    expect($component->html())->toMatch(
        '/data-test="deployment-row".*?block whitespace-pre-wrap break-words font-mono text-recovery-teal" data-test="deploy-path"[^>]*>\s*'
        .preg_quote($deployment->deploy_path, '/').'/s'
    );
});

test('migrate deploy checkbox carries adjacent label and renders managed sentence as hint', function (): void {
    Application::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Coolify App',
        'image' => 'coolify/coolify:latest',
        'metadata' => [
            'labels' => [
                'coolify.resource' => 'true',
            ],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('Start stacks after the data lands')
        ->assertSee("This server's stacks are managed by Coolify. Storvanta will deliver the data but not start the stack unless you tick the box.");
});

test('backup compose summary renders stack label and not raw project', function (): void {
    $snapshotId = str_repeat('b', 64);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => $snapshotId,
        'completed_at' => now(),
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => $snapshotId,
                'stored_bytes' => 2048,
            ],
            'db_dumps' => [],
            'compose_files' => [
                ['project' => 'z9q8w7e6', 'working_dir' => '/app', 'files' => ['/app/docker-compose.yml']],
            ],
        ],
    ]);

    config(['application_naming.words' => ['sunshine']]);
    Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'z9q8w7e6',
        'slug' => 'web-app',
        'image' => 'web-app:latest',
        'container_name' => 'z9q8w7e6-1',
        'compose_working_dir' => '/srv/web-app',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id);

    $component->assertSee('web-sunshine')
        ->assertDontSee('z9q8w7e6');
});

/**
 * Test: Deploy source inputs render for SKIP/EXCLUDE items in fresh mode
 * - SKIP/EXCLUDE items with applications that have staged compose entries get deploy-source input
 * - ASK/!included items show "Not copied" display only (no input)
 * - Input defaults to deploy_source_path or storage item host_path
 * - Items without applications or without staged compose entries show "Deploy source not required"
 */
test('fresh mode renders deploy source inputs for SKIP/EXCLUDE plan items with defaults', function (): void {
    // Create a backup with manifest for the source server, associated with the plan
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    // Create applications for the storage items
    $skipApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $excludeApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'api', 'com.docker.compose.project' => 'web-app']],
    ]);

    $askApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'worker', 'com.docker.compose.project' => 'web-app']],
    ]);

    // Add SKIP and EXCLUDE items (should get inputs)
    $skipStorage = StorageItem::factory()->forApplication($skipApp, 'Skip Volume', '/var/lib/skip')
        ->create([
            'host_path' => '/mnt/skip-volume',
            'size_bytes' => 1024 * 1024 * 100,
            'mount_type' => MountType::BIND,
        ]);

    $excludeStorage = StorageItem::factory()->forApplication($excludeApp, 'Exclude Volume', '/var/lib/exclude')
        ->create([
            'host_path' => '/mnt/exclude-volume',
            'size_bytes' => 1024 * 1024 * 200,
            'mount_type' => MountType::BIND,
        ]);

    $askStorage = StorageItem::factory()->forApplication($askApp, 'Ask Volume', '/var/lib/ask')
        ->create([
            'host_path' => '/mnt/ask-volume',
            'size_bytes' => 1024 * 1024 * 50,
            'mount_type' => MountType::BIND,
        ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $excludeItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
        'deploy_source_path' => '/custom/exclude/path', // pre-set deploy_source_path
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $askStorage->id,
        'policy' => Policy::ASK,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 50,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // SKIP item should have deploy source input with default from storage item host_path
    $component->assertSee('/mnt/skip-volume')
        ->assertSee('data-test="deploy-source-'.$skipStorage->id.'"', escape: false);

    // EXCLUDE item should have deploy source input with pre-set deploy_source_path
    $component->assertSee('/custom/exclude/path')
        ->assertSee('data-test="deploy-source-'.$excludeStorage->id.'"', escape: false);

    // ASK item should NOT have deploy source input (informational only)
    $component->assertDontSee('data-test="deploy-source-'.$askStorage->id.'"', escape: false)
        ->assertSee('Not copied');
});

/**
 * Test: Backup mode renders deploy source inputs from selected backup's plan
 */
test('backup mode renders deploy source inputs for SKIP/EXCLUDE items from backup plan', function (): void {
    // Create a backup with its own plan
    $backupPlan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
    ]);

    // Create applications for the storage items
    $skipApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $excludeApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'api', 'com.docker.compose.project' => 'web-app']],
    ]);

    $skipStorage = StorageItem::factory()->forApplication($skipApp, 'Backup Skip Volume', '/var/lib/backup-skip')
        ->create([
            'host_path' => '/mnt/backup-skip',
            'size_bytes' => 1024 * 1024 * 100,
            'mount_type' => MountType::BIND,
        ]);

    $excludeStorage = StorageItem::factory()->forApplication($excludeApp, 'Backup Exclude Volume', '/var/lib/backup-exclude')
        ->create([
            'host_path' => '/mnt/backup-exclude',
            'size_bytes' => 1024 * 1024 * 200,
            'mount_type' => MountType::BIND,
        ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $backupPlan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $excludeItem = BackupPlanItem::factory()->create([
        'plan_id' => $backupPlan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
        'deploy_source_path' => '/custom/backup/exclude/path',
    ]);

    $snapshotId = str_repeat('a', 64);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => $snapshotId,
        'completed_at' => now(),
        'plan_id' => $backupPlan->id,
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => $snapshotId,
                'stored_bytes' => 1234,
            ],
            'db_dumps' => [],
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id);

    // Should render deploy source inputs for SKIP/EXCLUDE from backup's plan
    $component->assertSee('/mnt/backup-skip')
        ->assertSee('data-test="deploy-source-'.$skipStorage->id.'"', escape: false);

    $component->assertSee('/custom/backup/exclude/path')
        ->assertSee('data-test="deploy-source-'.$excludeStorage->id.'"', escape: false);
});

/**
 * Test: Deploy source input value defaults to storage item host_path when deploy_source_path is null
 */
test('deploy source input defaults to storage item host_path when deploy_source_path is null', function (): void {
    // Create a backup with manifest for the source server, associated with the plan
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $storage = StorageItem::factory()->forApplication($app, 'Default Path Volume', '/var/lib/default')
        ->create([
            'host_path' => '/mnt/default-volume',
            'size_bytes' => 1024 * 1024 * 100,
            'mount_type' => MountType::BIND,
        ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Input should show the storage item's host_path as default
    $component->assertSee('/mnt/default-volume')
        ->assertSee('data-test="deploy-source-'.$storage->id.'"', escape: false);
});

/**
 * Test: Editing and saving deploy_source_path persists on the plan item
 */
test('editing deploy source input persists deploy_source_path on plan item', function (): void {
    // Create a backup with manifest for the source server, associated with the plan
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $storage = StorageItem::factory()->forApplication($app, 'Editable Volume', '/var/lib/editable')
        ->create([
            'host_path' => '/mnt/editable-volume',
            'size_bytes' => 1024 * 1024 * 100,
            'mount_type' => MountType::BIND,
        ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Initially shows host_path
    $component->assertSee('/mnt/editable-volume')
        ->assertSee('data-test="deploy-source-'.$storage->id.'"', escape: false);

    // Update the deploy_source_path via the component
    $component->set('deploySourcePaths.'.$planItem->id, '/new/custom/path');

    // Refresh the model
    $planItem->refresh();

    // Should persist the new value
    expect($planItem->deploy_source_path)->toBe('/new/custom/path');
});

/**
 * Tests for the updatedDeploySourcePaths hook: authorization, ownership,
 * and deploy_source_path validation.
 */
test('deploy source path update rejects a plan item id belonging to another server and leaves the row unchanged', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $otherPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $otherStorage = StorageItem::factory()->create([
        'server_id' => $otherServer->id,
        'host_path' => '/mnt/other',
    ]);

    $foreignItem = BackupPlanItem::factory()->create([
        'plan_id' => $otherPlan->id,
        'storage_item_id' => $otherStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->set('deploySourcePaths.'.$foreignItem->id, '/some/path');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger';
    });

    $foreignItem->refresh();
    expect($foreignItem->deploy_source_path)->toBeNull();
});

test('deploy source path update rejects a relative path data/x', function (): void {
    $storage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'host_path' => '/mnt/relative',
    ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->set('deploySourcePaths.'.$planItem->id, 'data/x');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger';
    });

    $planItem->refresh();
    expect($planItem->deploy_source_path)->toBeNull();
});

test('deploy source path update rejects a path containing a colon', function (): void {
    $storage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'host_path' => '/mnt/colon',
    ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->set('deploySourcePaths.'.$planItem->id, '/path/with:colon');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger';
    });

    $planItem->refresh();
    expect($planItem->deploy_source_path)->toBeNull();
});

test('deploy source path update rejects a path of 256 or more characters', function (): void {
    $storage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'host_path' => '/mnt/long',
    ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $longPath = '/'.str_repeat('a', 255);

    $component->set('deploySourcePaths.'.$planItem->id, $longPath);

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger';
    });

    $planItem->refresh();
    expect($planItem->deploy_source_path)->toBeNull();
});

test('deploy source path update persists a valid absolute path on the plan item', function (): void {
    $storage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'host_path' => '/mnt/valid',
    ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->set('deploySourcePaths.'.$planItem->id, '/var/www/app');

    $component->assertNotDispatched('toast-show');

    $planItem->refresh();
    expect($planItem->deploy_source_path)->toBe('/var/www/app');
});

/**
 * Test: SKIP item without application or staged compose entry shows "Deploy source not required"
 * (not a deploy source input)
 */
test('SKIP item without application or staged compose entry shows deploy source not required', function (): void {
    $storage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Value Path Volume',
        'mount_path' => '/var/lib/value',
        'host_path' => '/mnt/value-volume',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Should show "Deploy source not required" since no application with staged compose
    $component->assertSee('Deploy source not required');
});

/**
 * Test: typing a deploy source path enables open-migrate-confirm without a
 * server round trip (component state merged into unresolvedDeploySources).
 */
test('typing a deploy source path enables the open-migrate-confirm button', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $storage = StorageItem::factory()->forApplication($app, 'Untyped Volume', '/var/lib/untyped')
        ->create([
            'host_path' => null,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    // Create a backup with manifest for the plan (needed for fresh mode)
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    // The beforeEach plan's Cache EXCLUDE item has no host_path, so it would
    // stay unresolved; drop it so this item is the only deploy source.
    $this->planItem3->delete();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    expect($component->get('confirmBlocked'))->toBeTrue();

    $openButton = static function () use ($component): string {
        $html = $component->html();
        preg_match('/<button\b[^>]*\sdata-test="open-migrate-confirm"[^>]*>/', $html, $matches);
        expect($matches)->not->toBeEmpty();

        return $matches[0];
    };

    expect($openButton())->toMatch('/\sdisabled(\s|=|>)/');

    // The source input binds wire:model.live.debounce.300ms (not wire:model.defer),
    // so typing reaches updatedDeploySourcePaths without waiting for a poll request.
    $deploySourceInput = static function () use ($component, $storage): string {
        $html = $component->html();
        preg_match(
            '/<input\b[^>]*\sdata-test="deploy-source-'.$storage->id.'"[^>]*>/',
            $html,
            $matches,
        );
        expect($matches)->not->toBeEmpty();

        return $matches[0];
    };

    expect($deploySourceInput())->toContain('wire:model.live.debounce.300ms');
    expect($deploySourceInput())->not->toContain('wire:model.defer');

    // Type a path into the deploy source input.
    $component->set('deploySourcePaths.'.$planItem->id, '/typed/deploy/source');

    expect($component->get('confirmBlocked'))->toBeFalse();
    expect($openButton())->not->toMatch('/\sdisabled(\s|=|>)/');
});

/**
 * Test: confirming without an edit persists the effective deploy source
 * default (persisted deploy_source_path, else the storage item host_path).
 */
test('confirming without an edit persists the effective deploy source default', function (): void {
    Queue::fake();

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $storage = StorageItem::factory()->forApplication($app, 'Defaulted Volume', '/var/lib/defaulted')
        ->create([
            'host_path' => '/mnt/defaulted-volume',
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    // Create a backup with manifest for the plan (needed for fresh mode)
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    // The beforeEach plan's Cache EXCLUDE item has no host_path, so it would
    // stay unresolved; drop it so this item is the only deploy source.
    $this->planItem3->delete();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Seeded from the storage item host_path, so nothing is unresolved.
    expect($component->get('confirmBlocked'))->toBeFalse();

    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId !== null
            && $job->restoreId !== null;
    });

    $planItem->refresh();
    expect($planItem->deploy_source_path)->toBe('/mnt/defaulted-volume');
});

/**
 * Test: Deploy source requirement alignment with DeploySourceRequirement
 * - SKIP/EXCLUDE TMPFS items: no deploy source input rendered
 * - SKIP/EXCLUDE database volumes in labelled projects: no deploy source input rendered
 * - SKIP/EXCLUDE bind mounts in deployed projects: deploy source input rendered
 * - Backup-excluded application's items: no deploy source input rendered
 */
test('SKIP TMPFS item renders no deploy source input', function (): void {
    $tmpfsStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Tmpfs Cache',
        'mount_path' => '/tmp/cache',
        'host_path' => '/tmp/cache',
        'mount_type' => MountType::TMPFS,
        'is_tmpfs' => true,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $tmpfsStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // TMPFS item should NOT have deploy source input
    $component->assertDontSee('data-test="deploy-source-'.$tmpfsStorage->id.'"', escape: false)
        ->assertDontSee('data-test="deploy-source-'.$tmpfsStorage->id.'"', escape: false);
});

test('SKIP database volume in a labelled project renders no deploy source input', function (): void {
    $dbApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'postgres:15',
        'slug' => 'web-app-db',
        'container_name' => 'web-app-db-1',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db', 'com.docker.compose.project' => 'web-app']],
        'runtime_env' => ['POSTGRES_DB=app', 'POSTGRES_USER=app', 'POSTGRES_PASSWORD=secret'],
    ]);

    $dbVolumeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $dbApp->id,
        'name' => 'PostgreSQL Data',
        'mount_path' => '/var/lib/postgresql/data',
        'docker_volume_name' => 'web-app_db-data',
        'mount_type' => MountType::VOLUME,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $dbVolumeStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Database volume in labelled project should NOT have deploy source input
    $component->assertDontSee('data-test="deploy-source-'.$dbVolumeStorage->id.'"', escape: false);
});

test('SKIP bind in a deployed project renders deploy source input', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $bindStorage = StorageItem::factory()->forApplication($app, 'Web Data', '/var/www/html')
        ->create([
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $bindStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    // Create a backup with manifest for the plan (needed for fresh mode)
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Bind mount should HAVE deploy source input
    $component->assertSee('data-test="deploy-source-'.$bindStorage->id.'"', escape: false)
        ->assertSee('/opt/web/data');
});

test('backup-excluded application item renders no deploy source input', function (): void {
    $excludedApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
        'backup_excluded_at' => now(),
    ]);

    $bindStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $excludedApp->id,
        'name' => 'Excluded App Data',
        'mount_path' => '/var/www/html',
        'host_path' => '/opt/web/data',
        'mount_type' => MountType::BIND,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $bindStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Backup-excluded application's item should NOT have deploy source input
    $component->assertDontSee('data-test="deploy-source-'.$bindStorage->id.'"', escape: false);
});

test('deploy source input value attribute is the storage item host_path (regression guard)', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $storage = StorageItem::factory()->forApplication($app, 'Web Data', '/var/www/html')
        ->create([
            'host_path' => '/mnt/web-data',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="deploy-source-'.$storage->id.'"', escape: false);

    $html = $component->html();
    preg_match(
        '/<input\b[^>]*\sdata-test="deploy-source-'.$storage->id.'"[^>]*>/',
        $html,
        $matches,
    );

    expect($matches)->not->toBeEmpty();
    expect($matches[0])->toContain('value="/mnt/web-data"');
});

test('regenerable deploy-source requirement renders no input row (persistent only)', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $persistentStorage = StorageItem::factory()->forApplication($app, 'Web Data', '/var/www/html')
        ->create([
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => '/opt/web/cache',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $persistentClassification = Classification::factory()->create([
        'storage_item_id' => $persistentStorage->id,
        'data_nature' => DataNature::PERSISTENT,
    ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $persistentStorage->id,
        'classification_id' => $persistentClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('data-test="deploy-source-'.$persistentStorage->id.'"', escape: false)
        ->assertDontSee('data-test="deploy-source-'.$regenerableStorage->id.'"', escape: false)
        ->assertSee(__('The path points to where the excluded persistent data lives on the target; missing paths are created there.'));
});

test('regenerable deploy-source requirement with stale persisted path renders no input row', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => '/opt/web/cache',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => '/var/lib/docker/volumes/cache/_data',
    ]);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee('data-test="deploy-source-'.$regenerableStorage->id.'"', escape: false);
});

/**
 * Test: REGENERATABLE deploy-source requirement with no deploy_source_path and no host_path
 * is NOT counted as unresolved — confirmMigration with deployAfterRestore passes.
 */
test('regenerable deploy-source requirement with no paths is never unresolved and does not block confirm', function (): void {
    Queue::fake();

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => null,
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $regenerableItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    // Also create a persistent item WITH a valid path so the plan is otherwise valid
    $persistentStorage = StorageItem::factory()->forApplication($app, 'Web Data', '/var/www/html')
        ->create([
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $persistentClassification = Classification::factory()->create([
        'storage_item_id' => $persistentStorage->id,
        'data_nature' => DataNature::PERSISTENT,
    ]);

    $persistentItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $persistentStorage->id,
        'classification_id' => $persistentClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => '/opt/web/data',
    ]);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true);

    // The REGENERATABLE item should NOT be in unresolvedDeploySources
    $unresolved = $component->get('unresolvedDeploySources');
    expect($unresolved->contains('id', $regenerableItem->id))->toBeFalse()
        ->and($unresolved->contains('id', $persistentItem->id))->toBeFalse();

    // confirmMigration should succeed (no 'Deploy source paths required' toast)
    $component->call('confirmMigration');

    $component->assertNotDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && str_contains($params['slots']['text'] ?? '', 'Deploy source paths required');
    });

    Queue::assertPushed(RunMigrationJob::class);
});

test('backup mode hides deploy source section when all requirements are auto-resolvable', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => '/opt/web/cache',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $derivedStorage = StorageItem::factory()->forApplication($app, 'Derived Data', '/var/lib/derived')
        ->create([
            'host_path' => '/opt/web/derived',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $derivedClassification = Classification::factory()->create([
        'storage_item_id' => $derivedStorage->id,
        'data_nature' => DataNature::DERIVED,
    ]);

    $regenerableItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $derivedStorage->id,
        'classification_id' => $derivedClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id);

    $component->assertDontSee(__('Deploy source paths'))
        ->assertDontSee(__('The path points to where the excluded persistent data lives on the target; missing paths are created there.'))
        ->assertDontSee(__('These excluded volumes need a source path on the target host for deployment.'));
});

test('backup mode keeps deploy source section when a persistent requirement is present', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $persistentStorage = StorageItem::factory()->forApplication($app, 'Web Data', '/var/www/html')
        ->create([
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => '/opt/web/cache',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $persistentClassification = Classification::factory()->create([
        'storage_item_id' => $persistentStorage->id,
        'data_nature' => DataNature::PERSISTENT,
    ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $persistentStorage->id,
        'classification_id' => $persistentClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id);

    $component->assertSee(__('Deploy source paths'))
        ->assertSee(__('These excluded volumes need a source path on the target host for deployment.'));
});

test('fresh mode hides excluded-section hint when all requirements are auto-resolvable', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $regenerableStorage = StorageItem::factory()->forApplication($app, 'Cache Data', '/var/cache/app')
        ->create([
            'host_path' => '/opt/web/cache',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $derivedStorage = StorageItem::factory()->forApplication($app, 'Derived Data', '/var/lib/derived')
        ->create([
            'host_path' => '/opt/web/derived',
            'mount_type' => MountType::BIND,
            'size_bytes' => 1024 * 1024 * 100,
        ]);

    $regenerableClassification = Classification::factory()->create([
        'storage_item_id' => $regenerableStorage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $derivedClassification = Classification::factory()->create([
        'storage_item_id' => $derivedStorage->id,
        'data_nature' => DataNature::DERIVED,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $regenerableStorage->id,
        'classification_id' => $regenerableClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $derivedStorage->id,
        'classification_id' => $derivedClassification->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee(__('The path points to where the excluded persistent data lives on the target; missing paths are created there.'));
});

/*
|--------------------------------------------------------------------------
| Confirm-time rows (task-928)
|--------------------------------------------------------------------------
| Both rows exist from confirm time; the job fills them. These are the
| permanent acceptance tests for the restructure.
*/

test('(a) fresh confirm pre-creates a QUEUED Backup row and a QUEUED Restore row immediately', function (): void {
    Queue::fake();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $backup = Backup::query()
        ->where('server_id', $this->source->id)
        ->where('status', BackupStatus::QUEUED)
        ->first();

    $restore = Restore::query()
        ->where('target_server_id', $this->target->id)
        ->where('status', RestoreStatus::QUEUED)
        ->first();

    expect($backup)->not->toBeNull()
        ->and($restore)->not->toBeNull()
        ->and($restore->server_id)->toBe($this->source->id)
        ->and($restore->backup_id)->toBe($backup->id)
        ->and($restore->deploy_after_restore)->toBeFalse();

    Queue::assertPushed(RunMigrationJob::class, function (RunMigrationJob $job) use ($backup, $restore): bool {
        return $job->backupId === $backup->id
            && $job->restoreId === $restore->id;
    });
});

test('fresh-mode confirm creates the backup row with the MIGRATION trigger and the acting user', function (): void {
    Queue::fake();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $backup = Backup::query()
        ->where('server_id', $this->source->id)
        ->where('status', BackupStatus::QUEUED)
        ->first();

    expect($backup)->not->toBeNull()
        ->and($backup->trigger)->toBe(BackupTrigger::MIGRATION)
        ->and($backup->triggered_by)->toBe($this->user->id);
});

test('createQueuedRow owns the canonical QUEUED shape', function (): void {
    $repository = backup_repository_for($this->source, $this->destination);

    $backup = Backup::createQueuedRow($this->source, $this->plan, $repository, BackupTrigger::SCHEDULED, $this->user->id);

    expect($backup->status)->toBe(BackupStatus::QUEUED)
        ->and($backup->started_at)->toBeNull()
        ->and($backup->completed_at)->toBeNull()
        ->and($backup->trigger)->toBe(BackupTrigger::SCHEDULED)
        ->and($backup->triggered_by)->toBe($this->user->id)
        ->and($backup->manifest)->toBe(['db_dumps' => [], 'snapshot' => null]);
});

test('fresh-mode confirm writes deploy_after_restore true when checkbox ticked', function (): void {
    Queue::fake();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    $restore = Restore::query()
        ->where('target_server_id', $this->target->id)
        ->where('status', RestoreStatus::QUEUED)
        ->first();

    expect($restore)->not->toBeNull()
        ->and($restore->deploy_after_restore)->toBeTrue();
});

test('(b) the migration job fills the pre-created rows: the backup completes and the restore proceeds', function (): void {
    Queue::fake();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $backup = Backup::query()
        ->where('server_id', $this->source->id)
        ->where('status', BackupStatus::QUEUED)
        ->firstOrFail();

    $restore = Restore::query()
        ->where('target_server_id', $this->target->id)
        ->where('status', RestoreStatus::QUEUED)
        ->firstOrFail();

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->with(
            Mockery::type(Server::class),
            Mockery::type(BackupDestination::class),
            Mockery::type(BackupPlan::class),
            Mockery::on(fn (Backup $queued): bool => $queued->id === $backup->id),
            Mockery::type('int')
        )
        ->andReturnUsing(function (Server $source, BackupDestination $destination, BackupPlan $plan, Backup $queued, ?int $restoreId = null): Backup {
            $queued->update([
                'status' => BackupStatus::COMPLETED,
                'snapshot_id' => 'snap-migration',
                'completed_at' => now(),
            ]);

            return $queued->fresh();
        });

    (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner);

    expect($backup->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->fresh()->snapshot_id)->toBe('snap-migration')
        ->and($restore->fresh()->status)->toBe(RestoreStatus::QUEUED);

    Queue::assertPushed(RunRestoreJob::class, function (RunRestoreJob $job) use ($restore): bool {
        return $job->restoreId === $restore->id;
    });
});

test('(b) a failing backup flips the pre-created Backup AND Restore rows FAILED with the error', function (): void {
    Queue::fake();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $backup = Backup::query()
        ->where('server_id', $this->source->id)
        ->where('status', BackupStatus::QUEUED)
        ->firstOrFail();

    $restore = Restore::query()
        ->where('target_server_id', $this->target->id)
        ->where('status', RestoreStatus::QUEUED)
        ->firstOrFail();

    $runner = Mockery::mock(BackupRunner::class);
    $runner->shouldReceive('run')
        ->once()
        ->andThrow(new RuntimeException('restic exploded'));

    expect(fn () => (new RunMigrationJob($this->source->id, $this->target->id, $backup->id, $restore->id))->handle($runner))
        ->toThrow(RuntimeException::class, 'restic exploded');

    expect($backup->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($backup->fresh()->completed_at)->not->toBeNull()
        ->and($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->fresh()->completed_at)->not->toBeNull()
        ->and($restore->fresh()->error)->toContain('restic exploded');
});

test('(c) a guard rejection at confirm errors the confirm and creates NO rows', function (): void {
    Queue::fake();

    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'A RUNNING backup already exists for this source and its destination';
    });

    Queue::assertNotPushed(RunMigrationJob::class);

    expect(Backup::query()->where('status', BackupStatus::QUEUED)->count())->toBe(0)
        ->and(Restore::count())->toBe(0);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::MIGRATION_RUN->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $this->source->id,
        'result' => AuditResult::FAILURE->value,
    ]);
});

test('(d) backup-mode confirm creates no new Backup row', function (): void {
    Queue::fake();

    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-existing',
    ]);

    $before = Backup::count();

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    expect(Backup::count())->toBe($before)
        ->and($backup->fresh()->status)->toBe(BackupStatus::COMPLETED);

    $restore = Restore::query()
        ->where('backup_id', $backup->id)
        ->where('status', RestoreStatus::QUEUED)
        ->first();

    expect($restore)->not->toBeNull()
        ->and($restore->deploy_after_restore)->toBeFalse();

    Queue::assertPushed(RunMigrationJob::class, function (RunMigrationJob $job) use ($backup, $restore): bool {
        return $job->backupId === $backup->id
            && $job->restoreId === $restore->id;
    });
});

test('the migration wizard omits stale mounts from deploy-source and excluded sections', function (): void {
    Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => str_repeat('a', 64),
        'completed_at' => now(),
        'plan_id' => $this->plan->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'stale-app',
                    'working_dir' => '/opt/stale',
                    'files' => ['/opt/stale/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $staleApp = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'stale-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'stale-app']],
    ]);

    $staleStorage = StorageItem::factory()->forApplication($staleApp, 'Stale Volume', '/var/lib/stale')
        ->create([
            'server_id' => $this->source->id,
            'host_path' => '/mnt/stale-volume',
            'size_bytes' => 1024 * 1024 * 300,
            'mount_type' => MountType::BIND,
            'is_stale' => true,
            'stale_since' => now()->subDays(2),
        ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $staleStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 300,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $html = $component->html();

    // A stale mount can never be a deploy-source candidate or an excluded row.
    expect(substr_count($html, '/var/lib/stale'))->toBe(0);
    expect(substr_count($html, 'data-test="deploy-source-'.$staleStorage->id.'"'))->toBe(0);
});

test('backup-mode confirm writes deploy_after_restore true when checkbox ticked', function (): void {
    Queue::fake();

    $dest = BackupDestination::factory()->create(['user_id' => $this->user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $dest)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-existing',
    ]);

    Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    $restore = Restore::query()
        ->where('backup_id', $backup->id)
        ->where('status', RestoreStatus::QUEUED)
        ->first();

    expect($restore)->not->toBeNull()
        ->and($restore->deploy_after_restore)->toBeTrue();
});
