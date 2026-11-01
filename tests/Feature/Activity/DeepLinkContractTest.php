<?php

use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\RunType;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Activity\RunFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('backup deep link resolves to the expanded backup marker', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());
    $item = $items->firstWhere('type', RunType::BACKUP);
    expect($item)->not->toBeNull();

    $this->actingAs($user)
        ->get($item->url)
        ->assertOk()
        ->assertSeeHtml('backup-expanded-'.$backup->id);
});

it('restore deep link resolves to the highlighted restore marker', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => (string) Str::uuid(),
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/mnt/restore',
    ]);

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());
    $item = $items->firstWhere('type', RunType::RESTORE);
    expect($item)->not->toBeNull();

    $this->actingAs($user)
        ->get($item->url)
        ->assertOk()
        ->assertSeeHtml('restore-highlight-'.$restore->id);
});

it('verification deep link resolves to the highlighted run marker', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::PASSED,
    ]);

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());
    $item = $items->firstWhere('type', RunType::VERIFICATION);
    expect($item)->not->toBeNull();

    $this->actingAs($user)
        ->get($item->url)
        ->assertOk()
        ->assertSeeHtml('run-highlight-'.$run->id);
});

it('deployment deep link resolves to the highlighted deployment marker', function (): void {
    $user = User::factory()->create();
    $source = Server::factory()->create(['user_id' => $user->id]);
    $target = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'repository_id' => backup_repository_for($target, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => (string) Str::uuid(),
    ]);

    $migrationRestore = Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $migrationRestore->id,
        'project' => 'project-deep-link',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());
    $item = $items->firstWhere('type', RunType::DEPLOYMENT);
    expect($item)->not->toBeNull();

    $this->actingAs($user)
        ->get($item->url)
        ->assertOk()
        ->assertSeeHtml('deployment-highlight-'.$deployment->id);
});
