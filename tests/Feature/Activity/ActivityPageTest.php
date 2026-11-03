<?php

use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guests are redirected to login when visiting activity', function (): void {
    $this->get(route('activity.index'))->assertRedirect(route('login'));
});

test('owner sees all four run types with deep-link urls', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $targetServer = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($targetServer, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subMinutes(40),
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
        'started_at' => now()->subMinutes(30),
    ]);
    $verification = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(20),
    ]);
    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'project-x',
        'status' => DeploymentStatus::SUCCEEDED,
        'started_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($user);

    $response = $this->get(route('activity.index'))->assertOk();

    $response->assertSee(route('backups.destinations', ['tab' => 'history', 'backup' => $backup->id]));
    $response->assertSee(route('restores.create', ['restore' => $restore->id]));
    $response->assertSee(route('servers.verification', ['server' => $server->id, 'run' => $verification->id]));
    $response->assertSee(route('servers.migrate', ['server' => $server->id, 'deployment' => $deployment->id]));

    $response->assertSee("Backup #{$backup->id}");
    $response->assertSee("Restore #{$restore->id}");
    $response->assertSee(VerificationRunKind::INTEGRITY->label());
    $response->assertSee('project-x');
    $response->assertSee('Restore');
    $response->assertSee('Verification');
    $response->assertSee('Deployment');
});

test('another user runs are invisible on activity', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $otherServer = Server::factory()->create(['user_id' => $other->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $owner->id]);
    $otherDestination = BackupDestination::factory()->create(['user_id' => $other->id]);

    $backup = Backup::factory()->create(['server_id' => $server->id, 'repository_id' => backup_repository_for($otherServer, $destination)->id]);
    Backup::factory()->create(['server_id' => $otherServer->id, 'repository_id' => backup_repository_for($otherServer, $otherDestination)->id]);

    $restore = Restore::factory()->create(['server_id' => $server->id]);
    Restore::factory()->create(['server_id' => $otherServer->id]);

    VerificationRun::factory()->create(['server_id' => $server->id]);
    VerificationRun::factory()->create(['server_id' => $otherServer->id]);

    Deployment::factory()->create(['restore_id' => $restore->id]);

    $this->actingAs($other)
        ->get(route('activity.index'))
        ->assertOk()
        ->assertDontSee($server->name);
});

test('type and state url filters narrow the activity table', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $completedBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    $failedBackup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::FAILED,
    ]);

    $failedRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
        'status' => RestoreStatus::FAILED,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('activity.index', ['type' => 'backup', 'state' => 'failed']))
        ->assertOk();

    $response->assertSee(route('backups.destinations', ['tab' => 'history', 'backup' => $failedBackup->id]));
    $response->assertDontSee(route('backups.destinations', ['tab' => 'history', 'backup' => $completedBackup->id]));
    $response->assertDontSee(route('restores.create', ['restore' => $failedRestore->id]));
});

test('empty state copy appears when there are no runs', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('activity.index'))
        ->assertOk()
        ->assertSee('No runs yet');
});

test('in-flight bar and wire:poll.3s render only when a run is in flight', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('activity.index'))->assertOk();
    $response->assertSee('wire:poll.3s', false);
    $response->assertSee('runs in flight');

    // Terminal only
    Backup::query()->update(['status' => BackupStatus::COMPLETED]);
    // create fresh user with no in-flight
    $user2 = User::factory()->create();
    $server2 = Server::factory()->create(['user_id' => $user2->id]);
    $dest2 = BackupDestination::factory()->create(['user_id' => $user2->id]);
    Backup::factory()->create([
        'server_id' => $server2->id,
        'repository_id' => backup_repository_for($server2, $dest2)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $response2 = $this->actingAs($user2)->get(route('activity.index'))->assertOk();
    $response2->assertDontSee('wire:poll.3s', false);
});

test('a running backup or restore shows a progress bar while a terminal run shows none', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'progress_percent' => 42.5,
        'progress_bytes_done' => 100,
        'progress_total_bytes' => 200,
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 10.0,
        'progress_bytes_done' => 10,
        'progress_total_bytes' => 100,
    ]);

    $this->actingAs($user);

    $html = $this->get(route('activity.index'))->getContent();
    expect(substr_count($html, 'data-flux-progress'))->toBeGreaterThanOrEqual(2);
    expect(substr_count($html, 'data-test="ops-progress"'))->toBeGreaterThanOrEqual(2);

    // Terminal-only scenario
    $user2 = User::factory()->create();
    $server2 = Server::factory()->create(['user_id' => $user2->id]);
    $dest2 = BackupDestination::factory()->create(['user_id' => $user2->id]);
    Backup::factory()->create([
        'server_id' => $server2->id,
        'repository_id' => backup_repository_for($server2, $dest2)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $html2 = $this->actingAs($user2)->get(route('activity.index'))->getContent();
    expect(substr_count($html2, 'data-flux-progress'))->toBe(0);
    expect(substr_count($html2, 'data-test="ops-progress"'))->toBe(0);
});

test('zero-run user selecting the All type filter sees No runs yet', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::activity.index')
        ->set('type', '')
        ->set('state', '')
        ->assertSee('No runs yet');
});

test('non-empty feed at out-of-range page does not show No runs yet', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->count(26)->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
    ]);

    $this->actingAs($user)
        ->get(route('activity.index', ['page' => 99]))
        ->assertOk()
        ->assertDontSee('No runs yet');
});

test('the activity table renders as a horizontally scrollable region', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
    ]);

    $this->actingAs($user);

    $html = $this->get(route('activity.index'))->getContent();

    expect($html)->toContain('overflow-x-auto')
        ->and($html)->toContain('role="region"')
        ->and($html)->toContain('min-w-[56rem]');
});
