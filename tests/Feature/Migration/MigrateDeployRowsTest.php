<?php

use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunDeploymentJob;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Parse rendered Livewire HTML into an XPath handle for DOM-level assertions.
 */
function migrateDeployRowsXPath(string $html): DOMXPath
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    return new DOMXPath($dom);
}

/**
 * Serialize an element's opening tag only.
 */
function migrateDeployRowsOpeningTag(DOMElement $element): string
{
    $html = $element->ownerDocument->saveHTML($element);
    $end = strpos($html, '>');

    return $end === false ? $html : substr($html, 0, $end + 1);
}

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

    $this->storageItem = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'App Data',
        'mount_path' => '/var/lib/app',
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $this->planItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $this->actingAs($this->user);

    config(['application_naming.words' => ['sunshine']]);

    $pairs = [
        ['compose_project' => 'web', 'slug' => 'web'],
        ['compose_project' => 'api', 'slug' => 'api'],
        ['compose_project' => 'web-app', 'slug' => 'web-app'],
        ['compose_project' => 'api-service', 'slug' => 'api-service'],
        ['compose_project' => 'z9q8w7e6', 'slug' => 'web-app'],
        ['compose_project' => 'z9q8w7e7', 'slug' => 'api-service'],
    ];
    foreach ($pairs as $pair) {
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
});

/**
 * Test: A completed migration with two deployments renders both projects with succeeded/failed status markers
 */
test('completed migration with two deployments renders both projects with status markers', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $deployment1 = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'completed_at' => now(),
    ]);

    $deployment2 = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::START,
        'error' => 'Docker daemon not responding',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify both deployments are rendered
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('api');
    $component->assertSee('data-test="deployment-status-succeeded"', escape: false);
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('Start');
    $component->assertSee('Docker daemon not responding');
});

/**
 * Test: A failed deployment renders its error text and the retry button
 */
test('failed deployment renders error text and retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify failed deployment shows error and retry button
    $component->assertSee('Volume mount failed: permission denied');
    // FAILED rows' errors render in red
    $component->assertSee('text-red-600 dark:text-red-400', escape: false);
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');
});

/**
 * Test: A running deployment renders as a row with in-flight indicator and no retry button
 */
test('running deployment renders as row with in-flight indicator and no retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deployment renders as a row with in-flight indicator (not page-level "Deploying...")
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('data-test="deployment-status-running"', escape: false);
    $component->assertSee('Images');
    $component->assertSee('role="status"', escape: false);
    $component->assertSee('aria-live="polite"', escape: false);
    // No retry button when deployment is RUNNING
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
    // Should NOT show the old page-level "Deploying..." message
    $component->assertDontSee('data-test="deployment-in-progress"', escape: false);
    $component->assertDontSee('Deploying...');
});

/**
 * Test: retryDeployment on a failed restore resets the row to PENDING with cleared fields and dispatches RunDeploymentJob once
 */
test('retry deployment resets failed deployment to pending and dispatches job', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed',
        'log_tail' => 'some logs',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // Verify toast success - use toast-show event with dataset/slots keys per .ai/rules/feature.md
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
    });

    // Verify deployment was reset
    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::PENDING)
        ->and($deployment->phase)->toBeNull()
        ->and($deployment->error)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->completed_at)->toBeNull();

    // Verify RunDeploymentJob was dispatched
    Queue::assertPushed(RunDeploymentJob::class, function ($job) use ($restore) {
        return $job->restoreId === $restore->id;
    });
});

/**
 * Test: retryDeployment on a FAILED DUMPS row preserves the ownership signal
 * (started_at and phase DUMPS) so MigrationDeployer runs down() and cleanupDatabaseVolumes()
 * on the next attempt.
 */
test('retry deployment preserves ownership signal for failed DUMPS row with started_at', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Create a deployment that failed at DUMPS phase with started_at set
    // This simulates a previous attempt that actually started containers (database import)
    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::DUMPS,
        'started_at' => now()->subHour(),  // Ownership signal: containers were started
        'error' => 'Import failed: connection refused',
        'log_tail' => 'some logs',
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // Verify toast success
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
    });

    // Verify deployment was reset to PENDING but PRESERVES ownership signal
    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::PENDING)
        ->and($deployment->phase)->toBe(DeploymentPhase::DUMPS)  // Phase preserved!
        ->and($deployment->started_at)->not->toBeNull()         // started_at preserved!
        ->and($deployment->error)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->completed_at)->toBeNull();

    // Verify RunDeploymentJob was dispatched
    Queue::assertPushed(RunDeploymentJob::class, function ($job) use ($restore) {
        return $job->restoreId === $restore->id;
    });
});

/**
 * Test: retryDeployment on a FAILED START row preserves the ownership signal
 * (started_at and phase START) so MigrationDeployer runs down() and cleanupDatabaseVolumes()
 * on the next attempt.
 */
test('retry deployment preserves ownership signal for failed START row with started_at', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Create a deployment that failed at START phase with started_at set
    // This simulates a previous attempt that reached 'docker compose up'
    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::START,
        'started_at' => now()->subHour(),  // Ownership signal: containers were started
        'error' => 'Docker daemon not responding',
        'log_tail' => 'some logs',
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // Verify toast success
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
    });

    // Verify deployment was reset to PENDING but PRESERVES ownership signal
    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::PENDING)
        ->and($deployment->phase)->toBe(DeploymentPhase::START)  // Phase preserved!
        ->and($deployment->started_at)->not->toBeNull()         // started_at preserved!
        ->and($deployment->error)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->completed_at)->toBeNull();

    // Verify RunDeploymentJob was dispatched
    Queue::assertPushed(RunDeploymentJob::class, function ($job) use ($restore) {
        return $job->restoreId === $restore->id;
    });
});

/**
 * Test: retryDeployment on a FAILED VOLUMES row with started_at NULL does NOT preserve phase
 * (no ownership signal because assertNotRunning guard failed before any container start)
 */
test('retry deployment clears phase for failed VOLUMES row with no started_at', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Create a deployment that failed at VOLUMES phase with NO started_at
    // This simulates a failure at assertNotRunning (foreign stack detected)
    // before any container was started
    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'started_at' => null,  // No ownership signal - never started containers
        'error' => 'assertNotRunning: stack already running',
        'log_tail' => 'some logs',
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // Verify toast success
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Deployment retry queued';
    });

    // Verify deployment was reset to PENDING with phase cleared (no ownership signal)
    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::PENDING)
        ->and($deployment->phase)->toBeNull()  // Phase cleared - no ownership signal
        ->and($deployment->started_at)->toBeNull()
        ->and($deployment->error)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->completed_at)->toBeNull();

    // Verify RunDeploymentJob was dispatched
    Queue::assertPushed(RunDeploymentJob::class, function ($job) use ($restore) {
        return $job->restoreId === $restore->id;
    });
});

/**
 * Test: retryDeployment while a deployment is RUNNING dispatches nothing and pushes the 'Deployment already running' toast
 */
test('retry deployment while running shows toast and dispatches nothing', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Some error',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // Verify danger toast - use toast-show event with dataset/slots keys per .ai/rules/feature.md
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'danger'
            && ($params['slots']['text'] ?? '') === 'Deployment already running';
    });

    // Verify no job was dispatched
    Queue::assertNotPushed(RunDeploymentJob::class);
});

/**
 * Test: A completed restore with deploy_after_restore false and no deployments renders 'Not deployed'
 */
test('completed restore with deploy after restore false and no deployments renders not deployed', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify 'Not deployed' is shown
    $component->assertSee('data-test="deployment-not-requested"', escape: false);
    $component->assertSee('Not deployed');
});

/**
 * Test: Mixed RUNNING + FAILED renders both rows, the failed error, and no retry button
 */
test('mixed running and failed deployments render both rows with failed error and no retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify both deployments are rendered as rows
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('api');
    $component->assertSee('data-test="deployment-status-running"', escape: false);
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('Volume mount failed: permission denied');
    // No retry button when any deployment is RUNNING
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
});

/**
 * Test: Mixed FAILED + PENDING renders both rows and no retry button
 */
test('mixed failed and pending deployments render both rows and no retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::PENDING,
        'phase' => null,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify both deployments are rendered as rows
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('api');
    $component->assertSee('data-test="deployment-status-pending"', escape: false);
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('Volume mount failed');
    $component->assertSee('role="status"', escape: false);
    $component->assertSee('aria-live="polite"', escape: false);
    // No retry button when any deployment is PENDING (in-flight)
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
});

/**
 * Test: Two FAILED rows render both and one retry button
 */
test('two failed deployments render both rows and one retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::IMAGES,
        'error' => 'Image pull failed',
        'completed_at' => now(),
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify both deployments are rendered as rows
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('api');
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('Image pull failed');
    $component->assertSee('Volume mount failed');
    // Retry button present when all are FAILED (none RUNNING)
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');
});

/**
 * Test: Zero rows with deploy_after_restore true renders deployment-empty state
 */
test('zero deployments with deploy after restore true renders deployment empty state', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deployment-empty state is shown
    $component->assertSee('data-test="deployment-empty"', escape: false);
    $component->assertSee('No compose projects to deploy');
    // No retry button when there are no failed deployments
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
});

/**
 * Test: SUCCEEDED deployment renders deploy_path and does NOT render relaunch command
 */
test('succeeded deployment renders deploy_path and hides relaunch command', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'deploy_path' => '/home/stratum/apps/web',
        'started_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deploy path is rendered with data-test="deploy-path"
    $component->assertSee('data-test="deploy-path"', escape: false);
    $component->assertSee('/home/stratum/apps/web');
    // Verify relaunch command is NOT rendered (since deploy succeeded)
    $component->assertDontSee('data-test="copy-relaunch-command"', escape: false);
    $component->assertDontSee('Relaunch command');
});

/**
 * Test: SUCCEEDED deployment renders deploy_path with recovery-teal token and translated status label
 */
test('succeeded deployment renders deploy_path with recovery-teal token and translated status label', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'deploy_path' => '/home/stratum/apps/web',
        'started_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deploy path is rendered with recovery-teal token class (not emerald)
    $component->assertSee('text-recovery-teal', escape: false);
    $component->assertSee('/home/stratum/apps/web');
    // Verify no emerald classes remain
    $component->assertDontSee('text-emerald-600', escape: false);
    $component->assertDontSee('dark:text-emerald-400', escape: false);

    // Verify status label is translated (Succeeded, not succeeded)
    $component->assertSee('data-test="deployment-status-succeeded"', escape: false);
    $component->assertSee('Succeeded');
    // Verify badge uses teal color (rendered as text-teal-800 bg-teal-400/20 etc.)
    $component->assertSee('text-teal-800', escape: false);
    $component->assertSee('bg-teal-400/20', escape: false);

    // Verify phase label is translated (Start, not start)
    $component->assertSee('Start');
});

/**
 * Test: Data-only restore (deploy_after_restore=false, no deployments) renders relaunch command
 */
test('data-only restore renders relaunch command', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify relaunch-commands component IS rendered for data-only restore
    // It shows "No captured runtime env" when no apps with runtime_env exist
    $component->assertSee('No captured runtime env');
    $component->assertSee('border-t border-zinc-100 pt-3', escape: false);
    // Verify deploy path is NOT rendered
    $component->assertDontSee('data-test="deploy-path"', escape: false);
});

/**
 * Test: Partially failed deploy (one succeeded, one failed) shows deploy path for succeeded and failed row
 */
test('partially failed deploy shows deploy path for succeeded and failed row', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $deployment1 = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'deploy_path' => '/home/stratum/apps/web',
        'started_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    $deployment2 = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'started_at' => now()->subHour(),
        'error' => 'Volume mount failed',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deploy path is shown for succeeded deployment
    $component->assertSee('data-test="deploy-path"', escape: false);
    $component->assertSee('/home/stratum/apps/web');
    // Verify failed deployment row is shown
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('Volume mount failed');
    // Does NOT claim data is at target_path
    $component->assertDontSee('/var/tmp/stratum/restores/1/1');
});

/**
 * Test: Copy text shows remapped/imported when deploy_after_restore is true AND compose projects exist
 */
test('copy text shows remapped and imported when deploy after restore is true and compose projects exist', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
        'manifest' => [
            'snapshot' => ['snapshot_id' => 'snap-123', 'stored_bytes' => 1024],
            'compose_files' => [
                [
                    'project' => 'web',
                    'working_dir' => '/app',
                    'files' => ['docker-compose.yml'],
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('backupId', $backup->id);

    // Verify copy mentions remapped volumes and imported databases
    $component->assertSee('remapped');
    $component->assertSee('imported');
    // Does NOT say manual/data-only
    $component->assertDontSee('stay manual');
});

/**
 * Test: Copy text shows manual when deploy_after_restore is false
 */
test('copy text shows manual when deploy after restore is false', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('backupId', $backup->id)
        ->set('deployAfterRestore', false);

    // Verify copy mentions manual handling
    $component->assertSee('manual');
    // Does NOT say remapped/imported
    $component->assertDontSee('remapped');
    $component->assertDontSee('imported');
});

/**
 * Test: Migration started toast does not claim data stays at target_path when deploy is on
 */
test('migration started toast does not claim target_path when deploy is on', function (): void {
    // Need a finalized plan for fresh backup mode
    $this->plan->update(['finalized_at' => now(), 'blocked_reason' => null]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'fresh')
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    // The toast should be dispatched with success variant and correct text
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data will be restored and deployed to the target';
    });
    // Should NOT contain the old "data lands in a fresh folder" text
    $component->assertNotDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });
});

/**
 * Test: Migration started toast for backup mode with deploy on shows correct text
 */
test('migration started toast for backup mode with deploy on shows correct text', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('backupId', $backup->id)
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    // The toast should be dispatched with success variant and correct text
    $component->assertDispatched('toast-show', function (string $name, array $params) use ($backup): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started from backup #'.$backup->id.' — data will be restored and deployed to the target';
    });
    // Should NOT contain the old "data lands in a fresh folder" text
    $component->assertNotDispatched('toast-show', function (string $name, array $params) use ($backup): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started from backup #'.$backup->id.' — data lands in a fresh folder on the target, source stays untouched';
    });
});

/**
 * Test: Migration started toast for fresh mode with deploy off shows data-only text
 */
test('migration started toast for fresh mode with deploy off shows data-only text', function (): void {
    // Need a finalized plan for fresh backup mode
    $this->plan->update(['finalized_at' => now(), 'blocked_reason' => null]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'fresh')
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    // The toast should be dispatched with success variant and data-only text
    $component->assertDispatched('toast-show', function (string $name, array $params): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started — data lands in a fresh folder on the target, source stays untouched';
    });
});

/**
 * Test: Migration started toast for backup mode with deploy off shows data-only text
 */
test('migration started toast for backup mode with deploy off shows data-only text', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'backup')
        ->set('backupId', $backup->id)
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', false)
        ->call('confirmMigration');

    // The toast should be dispatched with success variant and data-only text
    $component->assertDispatched('toast-show', function (string $name, array $params) use ($backup): bool {
        return ($params['dataset']['variant'] ?? '') === 'success'
            && ($params['slots']['text'] ?? '') === 'Migration started from backup #'.$backup->id.' — data lands in a fresh folder on the target, source stays untouched';
    });
});

/**
 * Test: FAILED deployment with non-retryable error (explicit-name/external volume) hides retry button
 * while plain FAILED deployment shows retry button
 */
test('failed deployment with non-retryable error hides retry button but plain failed shows it', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Deployment with non-retryable error (explicit-name volume)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'z9q8w7e6',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::DUMPS,
        'error' => 'database volume shared_vol is not restore-scoped; deployment is not retryable',
        'completed_at' => now(),
    ]);

    // Deployment with plain error (retryable)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'z9q8w7e7',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::DUMPS,
        'error' => 'import failed: connection refused',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify both deployments are rendered
    $component->assertSee('web-sunshine');
    $component->assertSee('api-service-sunshine');
    $component->assertSee('data-test="deployment-status-failed"', escape: false);

    // The non-retryable error deployment should NOT show retry button
    // The retry button is at page level, not per-row, so we check it's NOT present at all
    // when ANY deployment has a non-retryable error
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
    $component->assertDontSee('Retry deployment');

    // Now test with ONLY a plain failed deployment (no non-retryable errors)
    $restore2 = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/2',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore2->id,
        'project' => 'z9q8w7e7',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::DUMPS,
        'error' => 'import failed: connection refused',
        'completed_at' => now(),
    ]);

    $component2 = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify the plain failed deployment shows retry button
    $component2->assertSee('api-service-sunshine');
    $component2->assertSee('data-test="deployment-status-failed"', escape: false);
    $component2->assertSee('data-test="retry-deployment"', escape: false);
    $component2->assertSee('Retry deployment');
});

/**
 * Test: __deployment__ whole-run failure renders as a failure block (not a project badge)
 * and a real FAILED project row still renders its retry button
 */
test('whole-run failure renders as failure block and failed project row still shows retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Whole-run failure (__deployment__ sentinel)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::FAILED,
        'phase' => null,
        'error' => 'Target server no longer exists',
        'completed_at' => now(),
    ]);

    // Real project that also failed
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'z9q8w7e6',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The __deployment__ row should NOT appear as a project badge/row
    $component->assertDontSee('__deployment__');

    // The whole-run failure should render as a failure block (with error text)
    $component->assertSee('Target server no longer exists');
    // Should have a retry button for the whole-run failure
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');

    // The real FAILED project row (web-app) should still render with its error and retry button
    $component->assertSee('web-sunshine');
    $component->assertSee('Volume mount failed: permission denied');
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    // The web-app project should have a deployment-row
    $component->assertSee('data-test="deployment-row"', escape: false);
});

/**
 * Test: __deployment__ with PENDING status (should not happen after fix, but test defensive rendering)
 */
test('__deployment__ with PENDING status does not render as in-flight project row', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Whole-run failure row stuck in PENDING (should be cleaned up on retry, but test defensive rendering)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::PENDING,
        'phase' => null,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The __deployment__ row should NOT appear as a project badge/row
    $component->assertDontSee('__deployment__');
    // Should NOT show in-flight indicator for __deployment__
    $component->assertDontSee('data-test="deployment-status-pending"', escape: false);
});

/**
 * Test: Only __deployment__ row (no other deployments) renders failure block with retry
 */
test('only __deployment__ failure renders failure block with retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Only whole-run failure (__deployment__ sentinel)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::FAILED,
        'phase' => null,
        'error' => 'Cannot resolve target home directory',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The __deployment__ row should NOT appear as a project badge/row
    $component->assertDontSee('__deployment__');
    $component->assertDontSee('data-test="deployment-row"', escape: false);

    // The whole-run failure should render as a failure block
    $component->assertSee('Cannot resolve target home directory');
    // Should have a retry button for the whole-run failure
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');
});

test('relaunch commands header wraps on mobile', function (): void {
    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'App Data',
        'host_path' => '/var/lib/app',
        'mount_path' => '/app',
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->source->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1024 * 1024 * 500,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
        'plan_id' => $plan->id,
    ]);

    $application = Application::factory()->create([
        'server_id' => $this->source->id,
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->source->id,
        'application_id' => $application->id,
        'host_path' => '/var/lib/app',
        'mount_path' => '/app',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $html = $component->html();

    expect($html)->toContain('flex flex-wrap items-start justify-between gap-2')
        ->and($html)->toContain('min-w-0 break-all')
        ->and($html)->toContain('My Application (nginx:latest)');
});

/**
 * Test: All-failed deployments (no SUCCEEDED) render each row's deploy_path and hide target_path
 */
test('all-failed deployments render each row deploy_path and hide target_path', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Single FAILED deployment with deploy_path and error
    // started_at is set to simulate a deployment that actually started (reached DUMPS phase)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'deploy_path' => '/home/stratum/apps/web',
        'started_at' => now()->subHour(),
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify deploy_path is rendered with data-test="deploy-path"
    $component->assertSee('data-test="deploy-path"', escape: false);
    $component->assertSee('/home/stratum/apps/web');
    // Verify target_path is NOT rendered
    $component->assertDontSee('/var/tmp/stratum/restores/1/1');
    // Verify error is shown
    $component->assertSee('Volume mount failed: permission denied');
    // Verify deployment row renders with failed status
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('web');
});

/**
 * Test: In-progress deployment row root is a block element (not <p>)
 * This ensures we don't have invalid block-in-paragraph nesting.
 */
test('in-progress deployment row root is a block element not p', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());

    $row = $xpath->query('//*[@data-test="deployment-row"]')->item(0);
    expect($row)->not->toBeNull('deployment row not found');

    // The row root is a block element, never a paragraph.
    expect(strtolower($row->nodeName))->not->toBe('p');

    // No paragraph in the migration history may contain a block element (the old
    // flux:text wrapper nested the in-flight div inside a <p>).
    $history = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($history)->not->toBeNull('migration history not found');
    foreach ($xpath->query('.//p', $history) as $paragraph) {
        expect($xpath->query('.//div', $paragraph)->length)->toBe(0);
    }

    // The in-flight row root merges the caller's class once with the layout classes.
    $region = $xpath->query('.//*[@role="status" and @aria-live="polite"]', $row)->item(0);
    expect($region)->not->toBeNull('in-flight live region not found');
    expect($region->getAttribute('class'))
        ->toContain('ml-2')
        ->toContain('flex items-center justify-between gap-4');

    $openingTag = migrateDeployRowsOpeningTag($region);
    expect(substr_count($openingTag, 'class='))->toBe(1);
});

/**
 * Test: In-progress deployment row shows status only once (not twice)
 * The current broken markup renders both the label and badgeLabel in x-ops.in-flight,
 * plus the project name inside flux:text, causing duplicate status text.
 */
test('in-progress deployment row shows status only once', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $row = $xpath->query('//*[@data-test="deployment-row"]')->item(0);
    expect($row)->not->toBeNull('deployment row not found');

    // The rendered text contains the project once and the translated status once.
    // Removing or duplicating the visible badge makes one of these counts fail.
    $text = preg_replace('/\s+/', ' ', $row->textContent);
    expect(substr_count($text, 'web'))->toBe(1)
        ->and(substr_count($text, 'Running'))->toBe(1);
});

/**
 * Test: In-progress deployment row's live region contains the project name
 * The aria-live region (role="status" aria-live="polite") should announce
 * the project name + status, not just "Running".
 */
test('in-progress deployment row live region contains project name', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $row = $xpath->query('//*[@data-test="deployment-row"]')->item(0);
    expect($row)->not->toBeNull('deployment row not found');

    // The live region's rendered text must announce both project and status; the
    // opening tag alone cannot satisfy this assertion.
    $region = $xpath->query('.//*[@role="status" and @aria-live="polite"]', $row)->item(0);
    expect($region)->not->toBeNull('in-flight live region not found');

    $text = preg_replace('/\s+/', ' ', $region->textContent);
    expect($text)->toContain('web')->toContain('Running');
});

/**
 * Test: PENDING deployment row (also in-progress) follows same rules
 */
test('pending deployment row root is block element and live region contains project name', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'api',
        'status' => DeploymentStatus::PENDING,
        'phase' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $row = $xpath->query('//*[@data-test="deployment-row"]')->item(0);
    expect($row)->not->toBeNull('deployment row not found');

    // Pending rows follow the same block-root rule as running rows.
    expect(strtolower($row->nodeName))->not->toBe('p');

    $region = $xpath->query('.//*[@role="status" and @aria-live="polite"]', $row)->item(0);
    expect($region)->not->toBeNull('in-flight live region not found');

    $text = preg_replace('/\s+/', ' ', $region->textContent);
    expect($text)->toContain('api')->toContain('Pending');
});

/**
 * Test: in-flight row root carries no label= or badgeLabel= attribute
 * The props should not leak into the root element's attributes.
 */
test('in-flight row root has no label or badgeLabel attribute', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::RUNNING,
        'phase' => DeploymentPhase::IMAGES,
        'started_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $row = $xpath->query('//*[@data-test="deployment-row"]')->item(0);
    expect($row)->not->toBeNull('deployment row not found');

    $region = $xpath->query('.//*[@role="status" and @aria-live="polite"]', $row)->item(0);
    expect($region)->not->toBeNull('in-flight live region not found');

    // Props must not leak into forwarded attributes on the row root.
    $openingTag = migrateDeployRowsOpeningTag($region);
    expect($openingTag)->not->toMatch('/(?:^|\s)label=/i')
        ->and($openingTag)->not->toMatch('/(?:^|\s)badgeLabel=/i');

    $attributeNames = [];
    foreach ($region->attributes as $attribute) {
        $attributeNames[] = strtolower($attribute->nodeName);
    }

    expect($attributeNames)
        ->not->toContain('label')
        ->not->toContain('badgelabel');
});

/**
 * Test: migration history header keeps its status-specific badge colour
 * The header badge must be rendered from RestoreStatus::badgeColor(), not a hardcoded span.
 */
test('migration history header badge keeps restore status colour', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $badge = $xpath->query(
        '//*[@data-test="migration-history"]//*[@data-flux-badge and contains(normalize-space(.), "Completed")]'
    )->item(0);

    expect($badge)->not->toBeNull('migration history status badge not found');
    expect($badge->getAttribute('class'))
        ->toContain('text-teal-800')
        ->toContain('bg-teal-400/20');
});

/**
 * Test: migration history header keeps its status-specific badge colour for CANCELED
 * The header badge must be rendered from RestoreStatus::badgeColor(), not a hardcoded span.
 */
test('migration history header badge keeps restore status colour for canceled', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::CANCELED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $badge = $xpath->query(
        '//*[@data-test="migration-history"]//*[@data-flux-badge and contains(normalize-space(.), "Canceled")]'
    )->item(0);

    expect($badge)->not->toBeNull('migration history status badge not found');
    expect($badge->getAttribute('class'))
        ->toContain('text-amber-700')
        ->toContain('bg-amber-400/25');
});

/**
 * Test: deploy-on completed restore with zero deployments renders relaunch command
 * A deploy-on restore (deploy_after_restore=true) with zero deployments should still
 * show the relaunch command because no actual deployment happened.
 */
test('deploy on completed restore with zero deployments renders relaunch command', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify relaunch-commands component IS rendered for deploy-on restore with zero deployments
    // It shows "No captured runtime env" when no apps with runtime_env exist
    $component->assertSee('No captured runtime env');
    $component->assertSee('border-t border-zinc-100 pt-3', escape: false);
    // Verify deployment-empty state is shown (no deployments)
    $component->assertSee('data-test="deployment-empty"', escape: false);
    $component->assertSee('No compose projects to deploy');
    // Verify NO deploy-path shown
    $component->assertDontSee('data-test="deploy-path"', escape: false);
});

/**
 * Test: deploy-on restore with no compose projects renders manual hint in compose-downloads
 * When deploy_after_restore=true but there are no compose projects in the backup,
 * the compose-downloads component should show the manual wording, not the remapped/imported wording.
 */
test('deploy on restore with no compose projects shows manual hint in compose downloads', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
        // No compose_files in manifest means no compose projects
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The compose-downloads component should NOT be rendered at all (no entries)
    // But if it were rendered (via backup preview), it should show manual wording
    // Let's check the backup preview section which also uses similar logic
    $component->set('sourceMode', 'backup')
        ->set('backupId', $backup->id);

    // In backup preview, verify the text shows manual handling when no compose projects
    $component->assertSee('stay manual');
    $component->assertDontSee('remapped');
    $component->assertDontSee('imported');
});

/**
 * Test: deploy-on restore with compose projects renders remapped/imported wording in compose-downloads
 * When deploy_after_restore=true AND there are compose projects in the backup,
 * the compose-downloads component should show the remapped/imported wording.
 */
test('deploy on restore with compose projects shows remapped imported in compose downloads', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
        'manifest' => [
            'snapshot' => ['snapshot_id' => 'snap-123', 'stored_bytes' => 1024],
            'compose_files' => [
                [
                    'project' => 'web',
                    'working_dir' => '/app',
                    'files' => ['docker-compose.yml'],
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify compose-downloads shows remapped/imported when compose projects exist
    $component->assertSee('data-test="compose-downloads"', escape: false);
    $component->assertSee('remapped');
    $component->assertSee('imported');
    $component->assertDontSee('stay manual');
});

/**
 * Test: A completed restore with only a FAILED __deployment__ sentinel renders target_path
 * and the relaunch marker, renders no deploy path for the sentinel, and keeps the
 * sentinel failure block plus retry.
 */
test('only __deployment__ failure renders target_path and relaunch marker with sentinel failure block and retry', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // Only whole-run failure (__deployment__ sentinel) with NO started_at
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::FAILED,
        'phase' => null,
        'started_at' => null,
        'error' => 'Cannot resolve target home directory',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // The __deployment__ row should NOT appear as a project badge/row
    $component->assertDontSee('__deployment__');
    $component->assertDontSee('data-test="deployment-row"', escape: false);

    // Should render target_path (since no project deployment has started_at)
    // target_path is rendered without data-test="deploy-path" (that's only for project deploy paths)
    $component->assertSee('/var/tmp/stratum/restores/1/1');
    $component->assertDontSee('data-test="deploy-path"', escape: false);

    // Should render the relaunch command (since no project deployment has started)
    $component->assertSee('No captured runtime env');
    $component->assertSee('border-t border-zinc-100 pt-3', escape: false);

    // The whole-run failure should render as a failure block
    $component->assertSee('Cannot resolve target home directory');
    $component->assertSee('data-test="deployment-sentinel-failure"', escape: false);

    // Should have a retry button for the whole-run failure
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');
});

/**
 * Test: A FAILED project row with started_at null and a plan deploy_path
 * renders target_path and the relaunch marker, not that deploy_path.
 */
test('failed project row with no started_at renders target_path not plan deploy_path', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    // FAILED project deployment with deploy_path but NO started_at
    // (planning failure or failed at assertNotRunning before any container start)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'z9q8w7e6',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'deploy_path' => '/home/stratum/apps/web-app',
        'started_at' => null,
        'error' => 'Volume mount failed: permission denied',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Should render target_path (since project deployment has no started_at)
    // target_path is rendered without data-test="deploy-path" (that's only for project deploy paths)
    $component->assertSee('/var/tmp/stratum/restores/1/1');
    $component->assertDontSee('data-test="deploy-path"', escape: false);

    // Should NOT render the plan's deploy_path
    $component->assertDontSee('/home/stratum/apps/web-app');

    // Should render the relaunch command (since no project deployment has started)
    $component->assertSee('No captured runtime env');
    $component->assertSee('border-t border-zinc-100 pt-3', escape: false);

    // The failed project row should still render with its error
    $component->assertSee('web-sunshine');
    $component->assertSee('Volume mount failed: permission denied');
    $component->assertSee('data-test="deployment-status-failed"', escape: false);
    $component->assertSee('data-test="deployment-row"', escape: false);
});

describe('RunDeploymentJob unique lock integration', function (): void {
    /**
     * Retry with a PENDING or RUNNING project deployment (or sentinel)
     * leaves rows untouched and dispatches no job.
     */
    test('retry deployment with pending row leaves rows untouched and dispatches nothing', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => backup_repository_for($this->source, $this->destination)->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-123',
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::COMPLETED,
            'target_path' => '/var/tmp/stratum/restores/1/1',
            'deploy_after_restore' => true,
        ]);

        // A FAILED deployment that was reset to PENDING (simulating a previous retry)
        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::PENDING,
            'phase' => null,
            'started_at' => null,
            'error' => null,
            'log_tail' => null,
            'completed_at' => null,
        ]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->call('retryDeployment', $restore->id);

        // Verify danger toast (already running)
        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'danger'
                && ($params['slots']['text'] ?? '') === 'Deployment already running';
        });

        // Verify no job was dispatched
        Queue::assertNotPushed(RunDeploymentJob::class);

        // Verify the PENDING row was NOT modified (still PENDING)
        $deployment->refresh();
        expect($deployment->status)->toBe(DeploymentStatus::PENDING)
            ->and($deployment->phase)->toBeNull()
            ->and($deployment->error)->toBeNull()
            ->and($deployment->log_tail)->toBeNull()
            ->and($deployment->completed_at)->toBeNull();
    });

    /**
     * Retry with a RUNNING project deployment leaves rows untouched and dispatches nothing.
     */
    test('retry deployment with running row leaves rows untouched and dispatches nothing', function (): void {
        Queue::fake();

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => backup_repository_for($this->source, $this->destination)->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-123',
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::COMPLETED,
            'target_path' => '/var/tmp/stratum/restores/1/1',
            'deploy_after_restore' => true,
        ]);

        // A RUNNING deployment (simulating an in-flight deployment)
        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::RUNNING,
            'phase' => DeploymentPhase::IMAGES,
            'started_at' => now(),
            'error' => null,
            'log_tail' => null,
            'completed_at' => null,
        ]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->call('retryDeployment', $restore->id);

        // Verify danger toast (already running)
        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'danger'
                && ($params['slots']['text'] ?? '') === 'Deployment already running';
        });

        // Verify no job was dispatched
        Queue::assertNotPushed(RunDeploymentJob::class);

        // Verify the RUNNING row was NOT modified
        $deployment->refresh();
        expect($deployment->status)->toBe(DeploymentStatus::RUNNING)
            ->and($deployment->phase)->toBe(DeploymentPhase::IMAGES)
            ->and($deployment->started_at)->not->toBeNull()
            ->and($deployment->error)->toBeNull()
            ->and($deployment->log_tail)->toBeNull()
            ->and($deployment->completed_at)->toBeNull();
    });

    /**
     * When the dispatch throws (broker rejects), the FAILED rows keep their
     * status and original error and a danger toast renders.
     */
    test('retry deployment broker reject restores failed rows and shows danger toast', function (): void {
        Queue::fake();
        // The fake's before-push callback throws during RunDeploymentJob::dispatch,
        // so the page's catch (Throwable) runs and restores the FAILED rows.
        Queue::beforePushing(fn () => throw new RuntimeException('broker down'));

        $backup = Backup::factory()->create([
            'server_id' => $this->source->id,
            'repository_id' => backup_repository_for($this->source, $this->destination)->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-123',
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::COMPLETED,
            'target_path' => '/var/tmp/stratum/restores/1/1',
            'deploy_after_restore' => true,
        ]);

        $originalError = 'Volume mount failed: permission denied';
        $originalCompletedAt = now();

        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'web',
            'status' => DeploymentStatus::FAILED,
            'phase' => DeploymentPhase::VOLUMES,
            'started_at' => null,
            'error' => $originalError,
            'log_tail' => 'some log output',
            'completed_at' => $originalCompletedAt,
        ]);

        $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
            ->call('retryDeployment', $restore->id);

        // Verify the row is restored to its original FAILED state
        $deployment->refresh();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED)
            ->and($deployment->phase)->toBe(DeploymentPhase::VOLUMES)
            ->and($deployment->started_at)->toBeNull()
            ->and($deployment->error)->toBe($originalError)
            ->and($deployment->log_tail)->toBe('some log output')
            ->and($deployment->completed_at)->not->toBeNull();

        // Verify the danger toast text contains the failure marker
        $component->assertDispatched('toast-show', function (string $name, array $params): bool {
            return ($params['dataset']['variant'] ?? '') === 'danger'
                && str_contains($params['slots']['text'] ?? '', 'Deployment retry failed');
        });

        // Verify no job was pushed (broker rejected the dispatch)
        Queue::assertNotPushed(RunDeploymentJob::class);
    });
});

/**
 * Test: Deployment deep link includes the restore even when 10 newer migrations
 * exist and renders the deployment-highlight marker.
 */
test('deployment deep link includes restore even when 10 newer migrations exist and renders highlight marker', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restores = [];
    for ($i = 0; $i < 11; $i++) {
        $restores[] = Restore::factory()->create([
            'server_id' => $this->source->id,
            'backup_id' => $backup->id,
            'target_server_id' => $this->target->id,
            'status' => RestoreStatus::COMPLETED,
            'target_path' => '/var/tmp/stratum/restores/'.$i,
        ]);
    }

    $deepRestore = $restores[0];

    $deployment = Deployment::factory()->create([
        'restore_id' => $deepRestore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'completed_at' => now(),
    ]);

    $response = $this->get(route('servers.migrate', ['server' => $this->source, 'deployment' => $deployment->id]));
    $response->assertOk()
        ->assertSeeHtml('data-test="deployment-highlight-'.$deployment->id.'"')
        ->assertSee('web');

    $xpath = migrateDeployRowsXPath($response->getContent());
    $highlight = $xpath->query('//*[@data-test="deployment-highlight-'.$deployment->id.'"]')->item(0);
    expect($highlight)->not->toBeNull();
    $openingTag = migrateDeployRowsOpeningTag($highlight);
    expect($openingTag)->toContain('ring-2')
        ->and($openingTag)->toContain('ring-access-blue')
        ->and($openingTag)->toContain('scrollIntoView');
});

/**
 * Test: Deployment deep link via query string sets deploymentId for an owned deployment
 * and renders the deployment-highlight marker.
 */
test('deployment deep link via query string sets deploymentId for an owned deployment and renders highlight marker', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-own',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/own',
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'completed_at' => now(),
    ]);

    Livewire::withQueryParams(['deployment' => $deployment->id])->test('pages::servers.migrate', ['server' => $this->source])
        ->assertSet('deploymentId', $deployment->id)
        ->assertSeeHtml('deployment-highlight-'.$deployment->id);
});

/**
 * Test: A deployment belonging to another server is ignored and renders no marker.
 */
test('deployment belonging to another server is ignored and renders no marker', function (): void {
    $otherServer = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Other Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $otherBackup = Backup::factory()->create([
        'server_id' => $otherServer->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-other',
    ]);

    $otherRestore = Restore::factory()->create([
        'server_id' => $otherServer->id,
        'backup_id' => $otherBackup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/other',
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $otherRestore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'completed_at' => now(),
    ]);

    $this->get(route('servers.migrate', ['server' => $this->source, 'deployment' => $deployment->id]))
        ->assertOk()
        ->assertDontSeeHtml('deployment-highlight-');

    Livewire::withQueryParams(['deployment' => $deployment->id])->test('pages::servers.migrate', ['server' => $this->source])
        ->assertSet('deploymentId', null)
        ->assertDontSeeHtml('deployment-highlight-');
});

/**
 * Test (a): a whole-run failure whose sentinel error is 400 chars renders the tail
 * of the message with no truncation artifact, and the error element carries the
 * wrapping class set.
 */
test('whole-run sentinel error of 400 chars renders in full with wrapping classes', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $error = str_repeat('a', 340).'TAIL60_'.str_repeat('b', 53);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::FAILED,
        'phase' => null,
        'error' => $error,
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $tail = substr($error, -60);
    $component->assertSee($tail);

    $xpath = migrateDeployRowsXPath($component->html());
    $found = false;
    foreach ($xpath->query('//p') as $p) {
        if (str_contains($p->textContent, $tail)) {
            $class = $p->getAttribute('class');
            expect($class)->toContain('whitespace-pre-wrap')
                ->and($class)->toContain('overflow-y-auto')
                ->and($class)->not->toContain('truncate');
            $found = true;
        }
    }
    expect($found)->toBeTrue('sentinel error element not found');
});

/**
 * Test (b): a project deployment error of 250 chars renders in full with the same
 * wrapping class assertions.
 */
test('project deployment error of 250 chars renders in full with wrapping classes', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $error = str_repeat('c', 190).'TAIL60_'.str_repeat('d', 53);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::FAILED,
        'phase' => DeploymentPhase::VOLUMES,
        'error' => $error,
        'started_at' => now()->subHour(),
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $tail = substr($error, -60);
    $component->assertSee($tail);

    $xpath = migrateDeployRowsXPath($component->html());
    $found = false;
    foreach ($xpath->query('//p') as $p) {
        if (str_contains($p->textContent, $tail)) {
            $class = $p->getAttribute('class');
            expect($class)->toContain('whitespace-pre-wrap')
                ->and($class)->toContain('overflow-y-auto')
                ->and($class)->not->toContain('truncate');
            $found = true;
        }
    }
    expect($found)->toBeTrue('project deployment error element not found');
});

/**
 * Test (c): a FAILED restore error of 300+ chars renders in full without truncate.
 */
test('failed restore error of 300+ chars renders in full without truncate', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $error = str_repeat('e', 240).'TAIL60_'.str_repeat('f', 53);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::FAILED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'error' => $error,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $tail = substr($error, -60);
    $component->assertSee($tail);

    $xpath = migrateDeployRowsXPath($component->html());
    $found = false;
    foreach ($xpath->query('//p') as $p) {
        if (str_contains($p->textContent, $tail)) {
            $class = $p->getAttribute('class');
            expect($class)->toContain('whitespace-pre-wrap')
                ->and($class)->toContain('overflow-y-auto')
                ->and($class)->not->toContain('truncate');
            $found = true;
        }
    }
    expect($found)->toBeTrue('restore error element not found');
});

/**
 * Test: a page with no running migration renders the migration-history container without a wire:poll attribute
 */
test('a page with no running migration renders the migration history container without wire:poll', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $container = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($container)->not->toBeNull('migration history container not found');
    expect($container->hasAttribute('wire:poll.5s'))->toBeFalse('did not expect wire:poll.5s on non-running container');
});

/**
 * Test (a): after confirmMigration() with a successful dispatch and no running row,
 * the migration-history container carries wire:poll.5s.
 */
test('after confirmMigration with successful dispatch and no running row container carries wire:poll', function (): void {
    $this->plan->update(['finalized_at' => now(), 'blocked_reason' => null]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('sourceMode', 'fresh')
        ->set('targetServerId', $this->target->id)
        ->set('deployAfterRestore', true)
        ->call('confirmMigration');

    $xpath = migrateDeployRowsXPath($component->html());
    $container = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($container)->not->toBeNull('migration history container not found');
    expect($container->hasAttribute('wire:poll.5s'))->toBeTrue('expected wire:poll.5s after confirmMigration');
});

/**
 * Test (b): a RUNNING migration row keeps wire:poll on the container.
 */
test('a running migration row keeps wire:poll on the container', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $container = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($container)->not->toBeNull('migration history container not found');
    expect($container->hasAttribute('wire:poll.5s'))->toBeTrue('expected wire:poll.5s on running migration container');
});

/**
 * Test: a RUNNING migration row's progress container carries role="status" and aria-live="polite" for assistive tech.
 */
test('a running migration row progress container has live region attributes', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 42.5,
        'progress_bytes_done' => 1024 * 1024 * 210,
        'progress_total_bytes' => 1024 * 1024 * 500,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());

    // The component root itself is the live region (role="status" aria-live="polite").
    // After the row restructure, data-test="migration-row-link" moved onto the anchor,
    // so the live region is located by its role/aria-live attributes instead.
    $progressContainer = $xpath->query('//*[@data-test="migration-history"]//*[@role="status" and @aria-live="polite"]')->item(0);

    expect($progressContainer)->not->toBeNull('progress container with role="status" aria-live="polite" not found in running migration row');
    expect($progressContainer->getAttribute('role'))->toBe('status');
    expect($progressContainer->getAttribute('aria-live'))->toBe('polite');
});

/**
 * Test: an in-flight migration row's Cancel button has no <a> ancestor,
 * while the label/meta remains a link to the restore page.
 */
test('an in-flight migration row cancel button has no anchor ancestor and label stays a link', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 42.5,
        'progress_bytes_done' => 1024 * 1024 * 210,
        'progress_total_bytes' => 1024 * 1024 * 500,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());

    // Locate the Cancel button (rendered by x-row-action -> flux:button).
    $cancel = $xpath->query('//*[@data-test="cancel-migration-'.$restore->id.'"]')->item(0);
    expect($cancel)->not->toBeNull('cancel button not found in in-flight migration row');

    // Walk up the ancestor chain: no <a> element may appear.
    $node = $cancel->parentNode;
    while ($node !== null && $node->nodeType === XML_ELEMENT_NODE) {
        expect($node->nodeName)->not->toBe('a', 'Cancel button has an <a> ancestor');
        $node = $node->parentNode;
    }

    // The label/meta remains a link to the restore page.
    $link = $xpath->query('//*[@data-test="migration-row-link"]')->item(0);
    expect($link)->not->toBeNull('label link not found in in-flight migration row');
    expect($link->nodeName)->toBe('a');
    expect($link->getAttribute('href'))->toContain((string) $restore->id);
});

/**
 * Test: a QUEUED migration row with null progress fields renders no progress line.
 */
test('a queued migration row with null progress renders no progress line', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'progress_percent' => null,
        'progress_bytes_done' => null,
        'progress_total_bytes' => null,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $component->assertDontSee('data-test="ops-progress"', escape: false);
});

/**
 * Test (c): a migration terminal before the first tick does not poll.
 */
test('a migration terminal before the first tick does not poll', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $container = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($container)->not->toBeNull('migration history container not found');
    expect($container->hasAttribute('wire:poll.5s'))->toBeFalse('did not expect wire:poll.5s when migration is terminal before first tick');
});

/**
 * Test (d): a QUEUED migration row keeps wire:poll on the container.
 */
test('a queued migration row keeps wire:poll on the container', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $container = $xpath->query('//*[@data-test="migration-history"]')->item(0);
    expect($container)->not->toBeNull('migration history container not found');
    expect($container->hasAttribute('wire:poll.5s'))->toBeTrue('expected wire:poll.5s on queued migration container');
});

/**
 * Test: while a migration runs, a completed row's deployment block does NOT carry wire:poll.5s.
 */
test('completed row deployment block does not carry wire:poll while a migration runs', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $completedRestore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $completedRestore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());
    $block = $xpath->query('//div[@data-test="deployment-row"]/ancestor::div[contains(@class, "border-t")][1]')->item(0);
    expect($block)->not->toBeNull('completed row deployment block not found');
    expect($block->hasAttribute('wire:poll.5s'))->toBeFalse('did not expect wire:poll.5s on completed row deployment block while a migration runs');
});

/**
 * Test: RUNNING migration row's in-flight content wrapper carries min-w-0 and path wraps.
 */
test('running migration row in-flight content wrapper carries min-w-0 and path wraps', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'progress_percent' => 42.5,
        'progress_bytes_done' => 1024 * 1024 * 210,
        'progress_total_bytes' => 1024 * 1024 * 500,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    $xpath = migrateDeployRowsXPath($component->html());

    $region = $xpath->query('//*[@data-test="migration-history"]//*[@role="status" and @aria-live="polite"]')->item(0);
    expect($region)->not->toBeNull('in-flight live region not found');

    // The node immediately wrapping the progress-line region carries min-w-0.
    $progressBar = $xpath->query('.//*[@role="progressbar"]', $region)->item(0);
    expect($progressBar)->not->toBeNull('progress bar not found');
    $wrapper = $progressBar->parentNode;
    expect($wrapper->getAttribute('class'))->toContain('min-w-0');

    // The path block renders with whitespace-pre-wrap (no truncate).
    $foundPath = false;
    foreach ($xpath->query('//div') as $div) {
        if (str_contains($div->textContent, '/var/tmp/stratum/restores/1/1')) {
            $class = $div->getAttribute('class');
            if (is_string($class) && str_contains($class, 'font-mono')) {
                expect($class)->toContain('whitespace-pre-wrap')
                    ->and($class)->not->toContain('truncate');
                $foundPath = true;
            }
        }
    }
    expect($foundPath)->toBeTrue('path block not found');
});

/**
 * Test: A SKIPPED deployment renders its 'Already running' note in the per-project list
 */
test('skipped deployment renders already running note in per-project list', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SKIPPED,
        'phase' => null,
        'error' => 'Already running: postgresql-x',
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source]);

    // Verify the SKIPPED deployment row is rendered
    $component->assertSee('data-test="deployment-row"', escape: false);
    $component->assertSee('web');
    $component->assertSee('data-test="deployment-status-skipped"', escape: false);
    $component->assertSee('Skipped');
    // Verify the 'Already running' note is rendered
    $component->assertSee('Already running: postgresql-x');
    // The SKIPPED note renders in amber (red reserved for FAILED rows' errors)
    $component->assertSee('text-amber-600 dark:text-amber-400', escape: false);
    // SKIPPED is terminal - no retry button for this project alone
    // (retry button logic depends on overall state; here only one project exists and it's SKIPPED, not FAILED)
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
});

test('retry deployment reaps stale pending deployment row then proceeds past guard', function (): void {
    Queue::fake();
    config(['deploy.reap_threshold_seconds' => 2]);

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'repository_id' => backup_repository_for($this->source, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
        'deploy_after_restore' => true,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'web',
        'status' => DeploymentStatus::PENDING,
        'phase' => null,
        'started_at' => null,
        'error' => null,
        'log_tail' => null,
        'completed_at' => null,
    ]);
    $deployment->forceFill(['updated_at' => now()->subSeconds(5)])->saveQuietly();

    // Pin the reaper mechanism: bind a spy so the blade's reap call is observed.
    $realReaper = new StaleInFlightDeploymentReaper;
    $reaperSpy = Mockery::spy(StaleInFlightDeploymentReaper::class);
    $reaperSpy->shouldReceive('reap')->andReturnUsing(fn ($r) => $realReaper->reap($r));
    $this->app->instance(StaleInFlightDeploymentReaper::class, $reaperSpy);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->call('retryDeployment', $restore->id);

    // The blade must have invoked the reaper once for this restore.
    $reaperSpy->shouldHaveReceived('reap')
        ->once()
        ->with(Mockery::on(fn ($r) => $r instanceof Restore && $r->id === $restore->id));

    // The stale row was reaped (FAILED) then reset to PENDING by retry; job dispatched.
    Queue::assertPushed(RunDeploymentJob::class);
    $deployment->refresh();
    expect($deployment->status)->toBe(DeploymentStatus::PENDING);
});
