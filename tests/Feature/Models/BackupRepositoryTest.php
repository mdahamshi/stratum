<?php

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
