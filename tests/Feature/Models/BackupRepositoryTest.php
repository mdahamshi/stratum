<?php

use App\Enums\DestinationCheckStatus;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

uses(RefreshDatabase::class);

test('belongs to a destination and a server', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect($repository->destination->is($destination))->toBeTrue()
        ->and($repository->server->is($server))->toBeTrue();
});

test('casts the repository password as encrypted', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'repository_password' => 'super-secret-repo-password',
    ]);

    $raw = DB::table('backup_repositories')->where('id', $repository->id)->first();

    expect($raw->repository_password)->not->toBe('super-secret-repo-password')
        ->and(Crypt::decryptString($raw->repository_password))->toBe('super-secret-repo-password')
        ->and($repository->repository_password)->toBe('super-secret-repo-password');
});

test('enforces one repository per destination and server', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect(fn () => BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]))->toThrow(QueryException::class);
});

test('cascades when the server is deleted', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $server->delete();

    expect(BackupRepository::find($repository->id))->toBeNull();
});

test('cascades when the destination is deleted', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $destination->delete();

    expect(BackupRepository::find($repository->id))->toBeNull();
});

test('the policy allows only the owning user', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $owner->id]);
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect(Gate::forUser($owner)->allows('view', $repository))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('update', $repository))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('delete', $repository))->toBeTrue();

    expect(Gate::forUser($other)->denies('view', $repository))->toBeTrue()
        ->and(Gate::forUser($other)->denies('update', $repository))->toBeTrue()
        ->and(Gate::forUser($other)->denies('delete', $repository))->toBeTrue();
});

test('returns null when the repository is purgeable', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect($repository->purgeRefusal())->toBeNull();
});

test('status returns error when last_check_status is error', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => now(),
        'last_check_status' => 'error',
    ]);

    expect($repository->status())->toBe('error');
});

test('status returns not_initialized when never initialized', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => null,
        'last_check_status' => null,
    ]);

    expect($repository->status())->toBe('not_initialized');
});

test('status returns initialized when initialized_at is set', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => now(),
        'last_check_status' => 'ok',
    ]);

    expect($repository->status())->toBe('initialized');
});

test('status returns purged when purged and no completed backups after', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'purged_at' => now(),
        'initialized_at' => now()->subDay(),
        'last_check_status' => 'ok',
    ]);

    expect($repository->status())->toBe('purged');
});

test('recordCheck INITIALIZED sets first stamp and preserves it on repeat', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => null,
        'last_check_status' => null,
    ]);

    $repository->recordCheck(DestinationCheckStatus::INITIALIZED);

    $first = $repository->fresh();
    expect($first->last_check_status)->toBe('ok')
        ->and($first->last_checked_at)->not->toBeNull()
        ->and($first->initialized_at)->not->toBeNull();

    $stamp = $first->initialized_at->toDateTimeString();

    $repository->refresh();
    $this->travel(1)->minutes();
    $repository->recordCheck(DestinationCheckStatus::INITIALIZED);

    expect($repository->fresh()->initialized_at->toDateTimeString())->toBe($stamp);
});

test('recordCheck UNINITIALIZED clears initialized_at', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => now(),
        'last_check_status' => 'ok',
    ]);

    $repository->recordCheck(DestinationCheckStatus::UNINITIALIZED);

    $fresh = $repository->fresh();
    expect($fresh->initialized_at)->toBeNull()
        ->and($fresh->last_check_status)->toBe('ok')
        ->and($fresh->last_checked_at)->not->toBeNull();
});

test('recordCheck FAILED leaves initialized_at untouched', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'initialized_at' => now()->subHour(),
        'last_check_status' => 'ok',
    ]);

    $before = $repository->initialized_at->toDateTimeString();

    $repository->recordCheck(DestinationCheckStatus::FAILED);

    $fresh = $repository->fresh();
    expect($fresh->last_check_status)->toBe('error')
        ->and($fresh->last_checked_at)->not->toBeNull()
        ->and($fresh->initialized_at->toDateTimeString())->toBe($before);
});

test('isPreferredForServer returns true when the repository destination is the server preferred destination', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'preferred_backup_destination_id' => $destination->id,
    ]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect($repository->isPreferredForServer())->toBeTrue();
});

test('isPreferredForServer returns false when the repository destination is not the server preferred destination', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $otherDestination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'preferred_backup_destination_id' => $otherDestination->id,
    ]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    expect($repository->isPreferredForServer())->toBeFalse();
});

test('isPreferredForServer returns false when the server is null', function (): void {
    $repository = new BackupRepository([
        'backup_destination_id' => 1,
    ]);
    $repository->setRelation('server', null);

    expect($repository->isPreferredForServer())->toBeFalse();
});
