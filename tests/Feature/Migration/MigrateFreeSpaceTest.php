<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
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

    $this->actingAs($this->user);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturn(new CommandResult(0, "1024\t/var/tmp/stratum/restores/1/1"));

    [$rootTree, $recording] = recordingRootTree($inner);

    app()->instance(ServerExecutor::class, $recording);

    $this->recording = $recording;
});

test('listing renders completed restore trees with host sizes', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee("#{$restore->id}")
        ->assertSee("#{$backup->id}")
        ->assertSee('/var/tmp/stratum/restores/1/1')
        ->assertSee('1 KB');

    // The trailing Actions cell pins to the right edge so the delete action
    // stays reachable while the restore-trees table scrolls horizontally.
    $html = $component->html();
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//*[@data-test="free-space-delete-'.$restore->id.'"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('selecting a target probes sizes once and re-renders do not probe', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $duCount = 0;

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use (&$duCount): CommandResult {
        if (str_contains($command, 'du -sb')) {
            $duCount++;
        }

        return new CommandResult(0, "1024\t/var/tmp/stratum/restores/1/1");
    });

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id)
        ->call('closeFreeSpaceModal');

    expect($duCount)->toBe(1);
    $component->assertSee('1 KB');
});

test('a failed probe renders sizes as unknown, not already removed', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturnUsing(function (): CommandResult {
        throw new RuntimeException('executor blew up');
    });

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    Log::shouldReceive('warning')->once();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee('already removed', escape: false);
    $component->assertSee('—');
});

test('a tree the probe omits is filtered from the listing', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $first = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $second = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/2/2',
    ]);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturnUsing(function ($srv, $command): CommandResult {
        return new CommandResult(1, "1024\t/var/tmp/stratum/restores/1/1");
    });

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('1 KB');
    $component->assertDontSee("free-space-delete-{$second->id}", escape: false);
});

test('a confirmed delete issues the sanctioned removal commands and writes an audit row', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toHaveCount(1);
    expect($this->recording->rootTreeCalls[0]['method'])->toBe('remove');
    expect($this->recording->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/1');

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'result' => AuditResult::SUCCESS->value,
        'resource_id' => $restore->id,
    ]);
});

test('a QUEUED restore tree never appears as deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee("free-space-delete-{$restore->id}", escape: false);
});

test('a RUNNING restore tree never appears as deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::RUNNING,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee("free-space-delete-{$restore->id}", escape: false);
});

test('an unauthorized user is forbidden', function (): void {
    $otherUser = User::factory()->create();

    $this->actingAs($otherUser);

    $this->get(route('servers.migrate', $this->source))->assertForbidden();
});

test('a completed restore with a RUNNING deployment is not deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::RUNNING,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee("free-space-delete-{$restore->id}", escape: false);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);
});

test('a completed restore with a PENDING deployment is not deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::PENDING,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);
});

test('a non-COMPLETED restore is not deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);
});

test('a completed restore belonging to another target is not deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->source->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);
});

test('removal failure records a FAILURE audit row and no success toast', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturnUsing(function ($srv, $command) {
        if (str_contains($command, '--entrypoint rm')) {
            return new CommandResult(1, '');
        }

        return new CommandResult(0, "1024\t/var/tmp/stratum/restores/1/1");
    });

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->call('deleteRestoreTree', $restore->id);

    expect($recording->rootTreeCalls)->toHaveCount(1);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'result' => AuditResult::FAILURE->value,
        'resource_id' => $restore->id,
    ]);

    $component->assertNotDispatched('toast-show', fn ($name, $params): bool => str_contains($params['slots']['text'] ?? '', 'Restore tree removed.'));
});

test('a completed restore with a true-flag SUCCEEDED deployment is not deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertDontSee("free-space-delete-{$restore->id}", escape: false);
    $component->assertDontSee("free-space-force-delete-{$restore->id}", escape: false);
    $component->assertSee('a deployed stack may still use this tree');

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);

    $component->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'warning'
        && str_contains($params['slots']['text'] ?? '', 'a deployed stack may still use this tree'));
});

test('a completed restore with a FAILED deployment remains deletable', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::FAILED,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee("free-space-delete-{$restore->id}", escape: false);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toHaveCount(1);
});

test('the free-space delete succeeds when the succeeded deployment does not bind the restore tree', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => false,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee("free-space-delete-{$restore->id}", escape: false);

    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toHaveCount(1);
    expect($this->recording->rootTreeCalls[0]['method'])->toBe('remove');
    expect($this->recording->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/1');

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'result' => AuditResult::SUCCESS->value,
        'resource_id' => $restore->id,
    ]);

    $component->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
        && str_contains($params['slots']['text'] ?? '', 'Restore tree removed.'));
});

test('a null-flag SUCCEEDED deployment shows force-delete affordance; delete without force is blocked, force-delete succeeds', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        // binds_restore_tree left null (conservative backfill)
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Force-delete affordance should be visible (not the blocked span)
    $component->assertSee("free-space-force-delete-{$restore->id}", escape: false);
    $component->assertDontSee("free-space-blocked-{$restore->id}", escape: false);

    // Calling deleteRestoreTree without force should still be blocked
    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);

    $component->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'warning'
        && str_contains($params['slots']['text'] ?? '', 'a deployed stack may still use this tree'));

    // Now force-delete should succeed
    $component->call('confirmForceDeleteRestoreTree', $restore->id);
    $component->call('forceDeleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toHaveCount(1);
    expect($this->recording->rootTreeCalls[0]['method'])->toBe('remove');
    expect($this->recording->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/1');

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'result' => AuditResult::SUCCESS->value,
        'resource_id' => $restore->id,
    ]);
});

test('a completed restore with only null-flag SUCCEEDED deployment shows force-delete affordance and force-deleting removes the tree', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        // binds_restore_tree left null (conservative backfill)
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Force-delete affordance should be visible (not the blocked span)
    $component->assertSee("free-space-force-delete-{$restore->id}", escape: false);
    $component->assertDontSee("free-space-blocked-{$restore->id}", escape: false);

    // Open the force-delete confirm modal
    $component->call('confirmForceDeleteRestoreTree', $restore->id);

    // Confirm force deletion
    $component->call('forceDeleteRestoreTree', $restore->id);

    // RootTree remove should be recorded
    expect($this->recording->rootTreeCalls)->toHaveCount(1);
    expect($this->recording->rootTreeCalls[0]['method'])->toBe('remove');
    expect($this->recording->rootTreeCalls[0]['path'])->toBe('/var/tmp/stratum/restores/1/1');

    // SUCCESS audit should be recorded
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'result' => AuditResult::SUCCESS->value,
        'resource_id' => $restore->id,
    ]);
});

test('a completed restore with true-flag SUCCEEDED deployment still shows blocked span with NO force affordance', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Blocked span should be visible
    $component->assertSee("free-space-blocked-{$restore->id}", escape: false);
    $component->assertSee('a deployed stack may still use this tree');

    // NO force-delete affordance
    $component->assertDontSee("free-space-force-delete-{$restore->id}", escape: false);

    // Calling deleteRestoreTree (without force) should still be blocked
    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);
});

test('force path without confirmation (guard called without force) still refuses', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        // binds_restore_tree left null (conservative backfill)
    ]);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    // Call deleteRestoreTree directly without force flag - should be blocked
    $component->call('deleteRestoreTree', $restore->id);

    expect($this->recording->rootTreeCalls)->toBe([]);
    $this->assertDatabaseMissing('audit_logs', [
        'resource_id' => $restore->id,
    ]);

    // Should show warning toast
    $component->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'warning'
        && str_contains($params['slots']['text'] ?? '', 'a deployed stack may still use this tree'));
});

test('deleting one restore tree removes it from the listing while the survivor keeps its size', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $first = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $second = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/2/2',
    ]);

    $duCall = 0;

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use (&$duCall): CommandResult {
        if (str_contains($command, 'du -sb')) {
            $duCall++;

            if ($duCall === 1) {
                return new CommandResult(0, "1024\t/var/tmp/stratum/restores/1/1\n2048\t/var/tmp/stratum/restores/2/2");
            }

            return new CommandResult(1, "2048\t/var/tmp/stratum/restores/2/2");
        }

        return new CommandResult(0, '');
    });

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee("free-space-delete-{$first->id}", escape: false)
        ->assertSee("free-space-delete-{$second->id}", escape: false);

    $component->call('deleteRestoreTree', $first->id);

    $component->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
        && str_contains($params['slots']['text'] ?? '', 'Restore tree removed.'));

    $component->assertSee("free-space-delete-{$second->id}", escape: false)
        ->assertSee('2 KB')
        ->assertDontSee("free-space-delete-{$first->id}", escape: false);
});

test('zero parseable rows with a du-class nonzero exit empties the listing', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturn(new CommandResult(1, ''));

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('No completed restore trees on this target.');
});

test('zero parseable rows with exit 255 keeps rows listed as unknown', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->source->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1',
    ]);

    $inner = Mockery::mock(ServerExecutor::class);
    $inner->shouldReceive('execute')->andReturn(new CommandResult(255, ''));

    [$rootTree, $recording] = recordingRootTree($inner);
    app()->instance(ServerExecutor::class, $recording);

    Log::shouldReceive('warning')->once();

    $component = Livewire::test('pages::servers.migrate', ['server' => $this->source])
        ->set('targetServerId', $this->target->id);

    $component->assertSee('—')
        ->assertSee("free-space-delete-{$restore->id}", escape: false);
});
