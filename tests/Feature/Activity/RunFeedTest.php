<?php

use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Enums\RunState;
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

uses(RefreshDatabase::class);

it('returns all four types ordered newest first', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subMinutes(40),
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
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

    $feed = app(RunFeed::class)->page($user, null, null, 25);

    expect($feed->total())->toBe(4);
    $types = collect($feed->items())->pluck('type')->all();
    expect($types)->toBe([RunType::DEPLOYMENT, RunType::VERIFICATION, RunType::RESTORE, RunType::BACKUP]);
});

it('hides another user runs across all four types', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $otherServer = Server::factory()->create(['user_id' => $other->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $otherDestination = BackupDestination::factory()->create(['user_id' => $other->id]);

    Backup::factory()->create(['server_id' => $server->id, 'repository_id' => backup_repository_for($otherServer, $destination)->id]);
    Backup::factory()->create(['server_id' => $otherServer->id, 'repository_id' => backup_repository_for($otherServer, $otherDestination)->id]);

    $restore = Restore::factory()->create(['server_id' => $server->id, 'target_server_id' => $server->id]);
    Restore::factory()->create(['server_id' => $otherServer->id]);

    VerificationRun::factory()->create(['server_id' => $server->id]);
    VerificationRun::factory()->create(['server_id' => $otherServer->id]);

    Deployment::factory()->create(['restore_id' => $restore->id]);
    $otherRestore = Restore::factory()->create(['server_id' => $otherServer->id, 'target_server_id' => $otherServer->id]);
    Deployment::factory()->create(['restore_id' => $otherRestore->id]);

    $feed = app(RunFeed::class)->page($user, null, null, 25);

    expect($feed->total())->toBe(4);
});

it('filters by type and state', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create(['server_id' => $server->id, 'repository_id' => backup_repository_for($server, $destination)->id, 'status' => BackupStatus::COMPLETED]);
    Backup::factory()->create(['server_id' => $server->id, 'repository_id' => backup_repository_for($server, $destination)->id, 'status' => BackupStatus::FAILED]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
        'status' => RestoreStatus::FAILED,
    ]);

    $feed = app(RunFeed::class)->page($user, RunType::BACKUP, RunState::FAILED, 25);
    expect($feed->total())->toBe(1);
    expect(collect($feed->items())->first()->state)->toBe(RunState::FAILED);
    expect(collect($feed->items())->first()->type)->toBe(RunType::BACKUP);

    $backupOnly = app(RunFeed::class)->page($user, RunType::BACKUP, null, 25);
    expect($backupOnly->total())->toBe(2);
    expect(collect($backupOnly->items())->pluck('type')->unique()->values()->all())->toBe([RunType::BACKUP]);
});

it('paginates and counts in-flight', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    foreach (range(1, 3) as $i) {
        Backup::factory()->create([
            'server_id' => $server->id,
            'repository_id' => backup_repository_for($server, $destination)->id,
            'status' => $i === 1 ? BackupStatus::RUNNING : BackupStatus::COMPLETED,
            'started_at' => now()->subMinutes($i),
        ]);
    }

    $feed = app(RunFeed::class)->page($user, null, null, 2);
    expect($feed->perPage())->toBe(2);
    expect($feed->total())->toBe(3);
    expect($feed->count())->toBe(2);

    expect(app(RunFeed::class)->inFlightCount($user))->toBe(1);
});

it('exposes deep-link urls', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $server->id,
        'status' => RestoreStatus::FAILED,
        'target_path' => '/mnt/restore',
    ]);

    $verification = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'project-y',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());

    $b = $items->firstWhere('type', RunType::BACKUP);
    expect($b->url)->toBe(route('backups.destinations', ['tab' => 'history', 'backup' => $backup->id]));
    expect($b->statusLabel)->toBe('Completed');
    expect($b->badgeColor)->toBe('teal');
    expect($b->title)->toBe(__('Backup #:id', ['id' => $backup->id]));
    expect($b->context)->toBe($destination->name);
    expect($b->serverName)->toBe($server->name);

    $r = $items->firstWhere('type', RunType::RESTORE);
    expect($r->url)->toBe(route('restores.create', ['restore' => $restore->id]));
    expect($r->statusLabel)->toBe('Failed');
    expect($r->badgeColor)->toBe('red');

    $v = $items->firstWhere('type', RunType::VERIFICATION);
    expect($v->url)->toBe(route('servers.verification', ['server' => $server->id, 'run' => $verification->id]));
    expect($v->title)->toBe(VerificationRunKind::RESTORE_TEST->label());
    expect($v->context)->toBe(__('Run #:id', ['id' => $verification->id]));

    $d = $items->firstWhere('type', RunType::DEPLOYMENT);
    expect($d->url)->toBe(route('servers.migrate', ['server' => $server->id, 'deployment' => $deployment->id]));
});

it('excludes the deployment sentinel and null-target deployments from page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $targetServer = Server::factory()->create(['user_id' => $user->id]);

    $migrationRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $migrationRestore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $sentinelRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $sentinelRestore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $sameHostRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => null,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $sameHostRestore->id,
        'project' => 'same-host-app',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $feed = app(RunFeed::class)->page($user, null, null, 25);

    $deployments = collect($feed->items())->where('type', RunType::DEPLOYMENT);
    expect($deployments)->toHaveCount(1);
    expect($deployments->first()->title)->toBe('web');
});

it('does not count a pending sentinel or running same-host deployment in inFlightCount', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $targetServer = Server::factory()->create(['user_id' => $user->id]);

    $migrationRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $migrationRestore->id,
        'project' => 'web',
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $sentinelRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $sentinelRestore->id,
        'project' => '__deployment__',
        'status' => DeploymentStatus::PENDING,
    ]);

    $sameHostRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => null,
        'status' => RestoreStatus::COMPLETED,
    ]);
    Deployment::factory()->create([
        'restore_id' => $sameHostRestore->id,
        'project' => 'same-host-app',
        'status' => DeploymentStatus::RUNNING,
    ]);

    expect(app(RunFeed::class)->inFlightCount($user))->toBe(0);
});

it('maps every run status in every feed arm without throwing', function (string $arm, string $status, string $expectedState): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    match ($arm) {
        'backup' => (function () use ($user, $server, $status): void {
            $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
            Backup::factory()->create([
                'server_id' => $server->id,
                'repository_id' => backup_repository_for($server, $destination)->id,
                'status' => BackupStatus::from($status),
            ]);
        })(),
        'restore' => Restore::factory()->create([
            'server_id' => $server->id,
            'target_server_id' => $server->id,
            'status' => RestoreStatus::from($status),
        ]),
        'verification' => VerificationRun::factory()->create([
            'server_id' => $server->id,
            'kind' => VerificationRunKind::INTEGRITY,
            'status' => VerificationRunStatus::from($status),
        ]),
        'deployment' => (function () use ($server, $status): void {
            $restore = Restore::factory()->create([
                'server_id' => $server->id,
                'target_server_id' => $server->id,
                'status' => RestoreStatus::COMPLETED,
            ]);
            Deployment::factory()->create([
                'restore_id' => $restore->id,
                'project' => 'project-status-test',
                'status' => DeploymentStatus::from($status),
            ]);
        })(),
    };

    $items = collect(app(RunFeed::class)->page($user, null, null, 25)->items());

    $item = $items->firstWhere('type', RunType::from($arm));
    expect($item)->not->toBeNull();
    expect($item->state)->toBe(RunState::from($expectedState));
})->with([
    'backup queued' => ['backup', BackupStatus::QUEUED->value, RunState::IN_FLIGHT->value],
    'backup running' => ['backup', BackupStatus::RUNNING->value, RunState::IN_FLIGHT->value],
    'backup completed' => ['backup', BackupStatus::COMPLETED->value, RunState::SUCCEEDED->value],
    'backup failed' => ['backup', BackupStatus::FAILED->value, RunState::FAILED->value],
    'backup canceled' => ['backup', BackupStatus::CANCELED->value, RunState::CANCELED->value],
    'restore queued' => ['restore', RestoreStatus::QUEUED->value, RunState::IN_FLIGHT->value],
    'restore running' => ['restore', RestoreStatus::RUNNING->value, RunState::IN_FLIGHT->value],
    'restore completed' => ['restore', RestoreStatus::COMPLETED->value, RunState::SUCCEEDED->value],
    'restore failed' => ['restore', RestoreStatus::FAILED->value, RunState::FAILED->value],
    'verification queued' => ['verification', VerificationRunStatus::QUEUED->value, RunState::IN_FLIGHT->value],
    'verification running' => ['verification', VerificationRunStatus::RUNNING->value, RunState::IN_FLIGHT->value],
    'verification passed' => ['verification', VerificationRunStatus::PASSED->value, RunState::SUCCEEDED->value],
    'verification failed' => ['verification', VerificationRunStatus::FAILED->value, RunState::FAILED->value],
    'verification canceled' => ['verification', VerificationRunStatus::CANCELED->value, RunState::CANCELED->value],
    'deployment pending' => ['deployment', DeploymentStatus::PENDING->value, RunState::IN_FLIGHT->value],
    'deployment running' => ['deployment', DeploymentStatus::RUNNING->value, RunState::IN_FLIGHT->value],
    'deployment succeeded' => ['deployment', DeploymentStatus::SUCCEEDED->value, RunState::SUCCEEDED->value],
    'deployment failed' => ['deployment', DeploymentStatus::FAILED->value, RunState::FAILED->value],
]);

it('orders equal sort_at rows by type ascending and same-type by id descending', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $targetServer = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $sortAt = now()->subMinutes(5);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'target_server_id' => $targetServer->id,
        'status' => RestoreStatus::COMPLETED,
        'started_at' => $sortAt,
    ]);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'project-tie',
        'status' => DeploymentStatus::SUCCEEDED,
        'started_at' => $sortAt,
    ]);

    $backupLow = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($targetServer, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => $sortAt,
    ]);

    $backupHigh = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($targetServer, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => $sortAt,
    ]);

    $verification = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => $sortAt,
    ]);

    $feed = app(RunFeed::class)->page($user, null, null, 25);

    $types = collect($feed->items())->pluck('type')->all();
    expect($types)->toBe([
        RunType::BACKUP,
        RunType::BACKUP,
        RunType::DEPLOYMENT,
        RunType::RESTORE,
        RunType::VERIFICATION,
    ]);

    $backupIds = collect($feed->items())
        ->where('type', RunType::BACKUP)
        ->pluck('id')
        ->all();
    expect($backupIds)->toBe([$backupHigh->id, $backupLow->id]);
});
