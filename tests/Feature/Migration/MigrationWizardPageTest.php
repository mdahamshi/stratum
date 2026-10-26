<?php

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\ResticRepository;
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
        ->call('confirmMigration');

    $component->assertDispatched('toast', variant: 'success', text: 'Migration started — data lands in a fresh folder on the target, source stays untouched');

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id;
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
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('confirmMigration');

    $component->assertDispatched('toast', variant: 'error', text: 'A RUNNING backup already exists for this source and its destination');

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

test('confirm blocked by QUEUED restore executing on target', function (): void {
    Queue::fake();

    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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

    $component->assertDispatched('toast', variant: 'error', text: 'A QUEUED or RUNNING restore already exists executing on the target');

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
        'destination_id' => $this->destination->id,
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

    $component->assertDispatched('toast', variant: 'error', text: 'A QUEUED or RUNNING restore already exists executing on the target');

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

test('recent migrations render with status and target name', function (): void {
    $existingBackup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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
        ->assertSee('COMPLETED')
        ->assertSee('Target Server')
        ->assertSee('/var/tmp/stratum/restores/1/1');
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
        'destination_id' => $this->destination->id,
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
        'server_id' => $this->target->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->target->id,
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
