<?php

use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunDeploymentJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Deployment;
use App\Models\Restore;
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
});

/**
 * Test: A completed migration with two deployments renders both projects with succeeded/failed status markers
 */
test('completed migration with two deployments renders both projects with status markers', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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
    $component->assertSee('start');
    $component->assertSee('Docker daemon not responding');
});

/**
 * Test: A failed deployment renders its error text and the retry button
 */
test('failed deployment renders error text and retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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
    $component->assertSee('data-test="retry-deployment"', escape: false);
    $component->assertSee('Retry deployment');
});

/**
 * Test: A running deployment renders 'Deploying...' and no retry button
 */
test('running deployment renders deploying text and no retry button', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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

    // Verify 'Deploying...' is shown and no retry button
    $component->assertSee('data-test="deployment-in-progress"', escape: false);
    $component->assertSee('Deploying...');
    $component->assertDontSee('data-test="retry-deployment"', escape: false);
});

/**
 * Test: retryDeployment on a failed restore resets the row to PENDING with cleared fields and dispatches RunDeploymentJob once
 */
test('retry deployment resets failed deployment to pending and dispatches job', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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

    // Verify toast success
    $component->assertDispatched('toast', variant: 'success');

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
 * Test: retryDeployment while a deployment is RUNNING dispatches nothing and pushes the 'Deployment already running' toast
 */
test('retry deployment while running shows toast and dispatches nothing', function (): void {
    Queue::fake();

    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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

    // Verify danger toast
    $component->assertDispatched('toast', variant: 'danger', text: 'Deployment already running');

    // Verify no job was dispatched
    Queue::assertNotPushed(RunDeploymentJob::class);
});

/**
 * Test: A completed restore with deploy_after_restore false and no deployments renders 'Not deployed'
 */
test('completed restore with deploy after restore false and no deployments renders not deployed', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'destination_id' => $this->destination->id,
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
