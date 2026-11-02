<?php

use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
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

it('marks QUEUED and RUNNING backups as in flight', function (): void {
    $queued = new Backup(['status' => BackupStatus::QUEUED]);
    $running = new Backup(['status' => BackupStatus::RUNNING]);
    $completed = new Backup(['status' => BackupStatus::COMPLETED]);

    expect($queued->isInFlight())->toBeTrue()
        ->and($running->isInFlight())->toBeTrue()
        ->and($completed->isInFlight())->toBeFalse();
});

it('reports an in-flight backup on the repository', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
    ]);

    expect($repository->hasInFlightBackup())->toBeTrue();

    $backup->update(['status' => BackupStatus::COMPLETED]);

    expect($repository->fresh()->hasInFlightBackup())->toBeFalse();
});

it('reports an in-flight restore on the repository', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    expect($repository->hasInFlightRestore())->toBeTrue();

    $restore->update(['status' => RestoreStatus::COMPLETED]);

    expect($repository->fresh()->hasInFlightRestore())->toBeFalse();
});
