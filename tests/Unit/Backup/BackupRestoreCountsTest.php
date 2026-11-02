<?php

use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

it('counts backups and restores for a repository', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $backup1 = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
    ]);
    $backup2 = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup1->id,
    ]);

    $counts = $repository->backupRestoreCounts();

    expect($counts['backups'])->toBe(2)
        ->and($counts['restores'])->toBe(1);
});

it('counts backups and restores across a destination repositories', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $backup1 = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
    ]);
    $backup2 = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup1->id,
    ]);

    $counts = $destination->backupRestoreCounts();

    expect($counts['backups'])->toBe(2)
        ->and($counts['restores'])->toBe(1);
});
