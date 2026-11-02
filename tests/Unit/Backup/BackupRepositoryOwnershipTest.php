<?php

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

it('is owned by the owning user', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect($repository->isOwnedBy($user))->toBeTrue()
        ->and($repository->isOwnedBy($user->id))->toBeTrue()
        ->and($repository->isOwnedBy($other))->toBeFalse()
        ->and($repository->isOwnedBy($other->id))->toBeFalse();
});
