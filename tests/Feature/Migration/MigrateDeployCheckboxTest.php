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
            && $job->backupId !== null
            && $job->restoreId !== null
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
            && $job->backupId !== null
            && $job->restoreId !== null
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
    $component->assertSee("This server's stacks are managed by Coolify. Storvanta will deliver the data but not start the stack unless you tick the box.");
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
    $component->assertSee("This server's stacks are managed by Dokploy. Storvanta will deliver the data but not start the stack unless you tick the box.");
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
            && $job->backupId !== null
            && $job->restoreId !== null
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

/**
 * Test: Migration blocked when deployAfterRestore=true and SKIP/EXCLUDE items have empty deploy_source_path
 * Should name the unresolved mounts in the block message
 */
test('deploy after restore blocked when SKIP/EXCLUDE items have empty deploy_source_path, names unresolved mounts', function (): void {
    Queue::fake();

    // Application whose compose_project appears as a status=ok compose entry
    // in the plan's backup manifest, so the SKIP/EXCLUDE items stay in the
    // required set and the block assertions hold.
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    // Create SKIP and EXCLUDE items with empty deploy_source_path
    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    $skipItem = BackupPlanItem::factory()->create([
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
        'deploy_source_path' => null,
    ]);

    // Staged compose entry in the plan's backup manifest (fresh mode reads
    // latestPlan->backup->manifest['compose_files']).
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

    // confirmBlocked should be true because deploy_source_path is empty for SKIP/EXCLUDE items
    expect($component->get('confirmBlocked'))->toBeTrue();

    // Should show callout naming the unresolved mounts
    $component->assertSee('data-test="callout-unresolved-deploy-sources"', escape: false);
    $component->assertSee('Skip Volume')
        ->assertSee('/var/lib/skip')
        ->assertSee('Exclude Volume')
        ->assertSee('/var/lib/exclude');

    // Try to confirm - should be blocked with toast
    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && str_contains($params['slots']['text'] ?? '', 'Skip Volume')
            && str_contains($params['slots']['text'] ?? '', '/var/lib/skip')
            && str_contains($params['slots']['text'] ?? '', 'Exclude Volume')
            && str_contains($params['slots']['text'] ?? '', '/var/lib/exclude');
    });

    Queue::assertNotPushed(RunMigrationJob::class);
});

/**
 * Test: Migration enabled when all SKIP/EXCLUDE items have deploy_source_path filled
 */
test('deploy after restore enabled when all SKIP/EXCLUDE items have deploy_source_path filled', function (): void {
    Queue::fake();

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'host_path' => '/mnt/skip-volume',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'host_path' => '/mnt/exclude-volume',
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    // Both have deploy_source_path set
    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => '/filled/skip/path',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
        'deploy_source_path' => '/filled/exclude/path',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true);

    // confirmBlocked should be false
    expect($component->get('confirmBlocked'))->toBeFalse();
    expect($component->get('unresolvedDeploySources'))->toBeEmpty();

    // Should not show the unresolved callout
    $component->assertDontSee('data-test="callout-unresolved-deploy-sources"', escape: false);

    // Modal button should be enabled
    $component->set('showConfirmModal', true);
    $html = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-migration"[^>]*>/', $html, $matches);
    expect($matches)->not->toBeEmpty();
    expect($matches[0])->not->toMatch('/\sdisabled(\s|=|>)/');

    // Confirm should work
    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->deployAfterRestore === true;
    });
});

/**
 * Test: Migration allowed with empty deploy_source_path when deployAfterRestore is false
 */
test('deploy after restore allowed with empty deploy_source_path when deployAfterRestore is false', function (): void {
    Queue::fake();

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'host_path' => '/mnt/skip-volume',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'host_path' => '/mnt/exclude-volume',
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    // Both have empty deploy_source_path
    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
        'deploy_source_path' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false);

    // confirmBlocked should be false (no deploy source requirement when deployAfterRestore is false)
    expect($component->get('confirmBlocked'))->toBeFalse();

    // Should not show the unresolved callout
    $component->assertDontSee('data-test="callout-unresolved-deploy-sources"', escape: false);

    // Confirm should work
    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->deployAfterRestore === false;
    });
});

/**
 * Test: Backup mode blocked when deployAfterRestore=true and SKIP/EXCLUDE items have empty deploy_source_path
 * Should name the unresolved mounts in the block message and disable the confirm button
 */
test('backup mode deploy after restore blocked when SKIP/EXCLUDE items have empty deploy_source_path, names unresolved mounts and disables button', function (): void {
    Queue::fake();

    // Application whose compose_project appears as a status=ok compose entry
    // in the backup manifest, so the SKIP/EXCLUDE items stay in the required set.
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    // Create a backup plan with SKIP/EXCLUDE items with empty deploy_source_path
    $backupPlan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
    ]);

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Backup Skip Volume',
        'mount_path' => '/var/lib/backup-skip',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Backup Exclude Volume',
        'mount_path' => '/var/lib/backup-exclude',
        'size_bytes' => 1024 * 1024 * 200,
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
        'deploy_source_path' => null,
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
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', true);

    // confirmBlocked should be true because deploy_source_path is empty for SKIP/EXCLUDE items
    expect($component->get('confirmBlocked'))->toBeTrue();

    // Should show callout naming the unresolved mounts
    $component->assertSee('data-test="callout-unresolved-deploy-sources"', escape: false);
    $component->assertSee('Backup Skip Volume')
        ->assertSee('/var/lib/backup-skip')
        ->assertSee('Backup Exclude Volume')
        ->assertSee('/var/lib/backup-exclude');

    // Modal button should be disabled
    $component->set('showConfirmModal', true);
    $component->assertSee('data-test="confirm-migration"', escape: false);
    $html = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-migration"[^>]*>/', $html, $matches);
    expect($matches)->not->toBeEmpty();
    expect($matches[0])->toMatch('/\sdisabled(\s|=|>)/');

    // Try to confirm - should be blocked with toast
    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && str_contains($params['slots']['text'] ?? '', 'Backup Skip Volume')
            && str_contains($params['slots']['text'] ?? '', '/var/lib/backup-skip')
            && str_contains($params['slots']['text'] ?? '', 'Backup Exclude Volume')
            && str_contains($params['slots']['text'] ?? '', '/var/lib/backup-exclude');
    });

    Queue::assertNotPushed(RunMigrationJob::class);
});

/**
 * Test: Fresh mode blocked test - verify modal button is disabled when unresolved
 */
test('fresh mode deploy after restore blocked shows disabled confirm button', function (): void {
    Queue::fake();

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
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
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true);

    // confirmBlocked should be true
    expect($component->get('confirmBlocked'))->toBeTrue();

    // Open modal and check button is disabled
    $component->set('showConfirmModal', true);
    $component->assertSee('data-test="confirm-migration"', escape: false);
    $html = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-migration"[^>]*>/', $html, $matches);
    expect($matches)->not->toBeEmpty();
    expect($matches[0])->toMatch('/\sdisabled(\s|=|>)/');
});

/**
 * Test: The unresolved-sources callout is visible while the confirm action is
 * blocked by empty deploy_source_path values.
 */
test('unresolved deploy sources callout is visible while the confirm action is blocked', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'host_path' => null,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'host_path' => null,
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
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
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true);

    expect($component->get('confirmBlocked'))->toBeTrue();

    // The callout is rendered on the page (reachable without opening the modal).
    $component->assertSee('data-test="callout-unresolved-deploy-sources"', escape: false);
    $component->assertSee('Skip Volume')
        ->assertSee('/var/lib/skip')
        ->assertSee('Exclude Volume')
        ->assertSee('/var/lib/exclude');
});

/**
 * Test: deployAfterRestore can be turned off while blocked by unresolved
 * deploy sources, lifting the block.
 */
test('deploy after restore can be turned off while blocked by unresolved deploy sources', function (): void {
    Queue::fake();

    $app = Application::factory()->create([
        'server_id' => $this->source->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web', 'com.docker.compose.project' => 'web-app']],
    ]);

    $skipStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Skip Volume',
        'mount_path' => '/var/lib/skip',
        'host_path' => null,
        'size_bytes' => 1024 * 1024 * 100,
    ]);

    $excludeStorage = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $app->id,
        'name' => 'Exclude Volume',
        'mount_path' => '/var/lib/exclude',
        'host_path' => null,
        'size_bytes' => 1024 * 1024 * 200,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $skipStorage->id,
        'policy' => Policy::SKIP,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 100,
        'deploy_source_path' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $excludeStorage->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1024 * 1024 * 200,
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
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true);

    expect($component->get('confirmBlocked'))->toBeTrue();
    $component->assertSee('data-test="callout-unresolved-deploy-sources"', escape: false);

    // Turn the toggle off while blocked.
    $component->set('deployAfterRestore', false);

    expect($component->get('confirmBlocked'))->toBeFalse();
    $component->assertDontSee('data-test="callout-unresolved-deploy-sources"', escape: false);

    // Confirming now dispatches the job with deployAfterRestore = false.
    $component->call('confirmMigration');

    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success';
    });

    Queue::assertPushed(RunMigrationJob::class, function ($job) {
        return $job->sourceServerId === $this->source->id
            && $job->targetServerId === $this->target->id
            && $job->backupId !== null
            && $job->restoreId !== null
            && $job->deployAfterRestore === false;
    });
});

/**
 * Test: managed orchestrator hint is associated with the checkbox via aria-describedby
 */
test('managed orchestrator hint is associated with the deploy checkbox via aria-describedby', function (): void {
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

    $html = $component->html();

    expect($html)->toMatch('/aria-describedby="[^"]*managed-orchestrator-hint[^"]*"/');
});
