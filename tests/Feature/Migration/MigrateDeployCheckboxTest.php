<?php

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunMigrationJob;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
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
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $this->planItem1 = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem1->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $this->actingAs($this->user);
});

/**
 * Test: Checkbox renders checked by default and confirmMigration dispatches RunMigrationJob with deployAfterRestore = true
 */
test('deploy after restore checkbox renders checked by default and dispatches RunMigrationJob with fourth argument true', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Checkbox should be checked by default
    $component->assertSee('data-test="deploy-after-restore"', escape: false);

    // The wire:model should be bound to true initially
    expect($component->get('deployAfterRestore'))->toBeTrue();

    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId === null
            && $job->deployAfterRestore === true;
    });

    // Assert audit log entry carries deploy_after_restore = true
    $log = AuditLog::where('action', AuditAction::MIGRATION_RUN->value)->where('resource_id', $this->source->id)->latest()->first();
    expect($log->context['deploy_after_restore'] ?? null)->toBeTrue();
});

/**
 * Test: Unticking the checkbox dispatches RunMigrationJob with deployAfterRestore = false
 */
test('unticking deploy after restore checkbox dispatches RunMigrationJob with fourth argument false', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId === null
            && $job->deployAfterRestore === false;
    });

    // Assert audit log entry carries deploy_after_restore = false
    $log = AuditLog::where('action', AuditAction::MIGRATION_RUN->value)->where('resource_id', $this->source->id)->latest()->first();
    expect($log->context['deploy_after_restore'] ?? null)->toBeFalse();
});

/**
 * Test: Source with coolify.* label renders checkbox unchecked plus callout text
 */
test('source with coolify label renders checkbox unchecked and callout with Coolify text', function (): void {
    Application::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Coolify App',
        'image' => 'coolify/coolify:latest',
        'metadata' => [
            'labels' => [
                'coolify.resource' => 'true',
                'coolify.uuid' => 'abc123',
            ],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Checkbox should be unchecked by default when managed
    expect($component->get('deployAfterRestore'))->toBeFalse();

    // Callout should be rendered with exact text
    $component->assertSee('data-test="callout-managed-orchestrator"', escape: false);
    $component->assertSee("This server's stacks are managed by Coolify. Stratum will deliver the data but not start the stack unless you tick the box.");
});

/**
 * Test: Source with dokploy.* label renders callout with Dokploy text
 */
test('source with dokploy label renders checkbox unchecked and callout with Dokploy text', function (): void {
    Application::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Dokploy App',
        'image' => 'dokploy/dokploy:latest',
        'metadata' => [
            'labels' => [
                'dokploy.app' => 'myapp',
                'dokploy.project' => 'prod',
            ],
        ],
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Checkbox should be unchecked by default when managed
    expect($component->get('deployAfterRestore'))->toBeFalse();

    // Callout should be rendered with exact text
    $component->assertSee('data-test="callout-managed-orchestrator"', escape: false);
    $component->assertSee("This server's stacks are managed by Dokploy. Stratum will deliver the data but not start the stack unless you tick the box.");
});

/**
 * Test: Ticking the box on a managed source dispatches true
 */
test('ticking deploy after restore on managed source dispatches RunMigrationJob with deployAfterRestore = true', function (): void {
    Queue::fake();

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
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true) // User ticks the box
        ->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId === null
            && $job->deployAfterRestore === true;
    });
});

/**
 * Test: audit_logs SUCCESS context carries deploy_after_restore in both fresh and backup mode
 */
test('audit logs success context carries deploy_after_restore in fresh mode', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    $log = AuditLog::where('action', AuditAction::MIGRATION_RUN->value)->where('resource_id', $this->source->id)->latest()->first();
    expect($log->context['deploy_after_restore'] ?? null)->toBeFalse();
});

test('audit logs success context carries deploy_after_restore in backup mode', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('targetServerId', $this->target->id)
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    $log = AuditLog::where('action', AuditAction::MIGRATION_RUN->value)->where('resource_id', $this->source->id)->latest()->first();
    expect($log->context['deploy_after_restore'] ?? null)->toBeTrue();
});
