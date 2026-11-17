<?php

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRepositoryProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('leaves initialized_at null at provisioning time (restic init is lazy)', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($repository->initialized_at)->toBeNull()
        ->and($repository->last_checked_at)->toBeNull()
        ->and($repository->last_check_status)->toBeNull();
});

test('creates one repository with the derived path and account retention defaults', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'path_prefix' => 'acme/backups/',
        'keep_daily' => 10,
        'keep_weekly' => 5,
        'keep_monthly' => 3,
    ]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect(BackupRepository::count())->toBe(1)
        ->and($repository->path)->toBe('acme/backups/server-'.$server->getKey())
        ->and($repository->keep_daily)->toBe(10)
        ->and($repository->keep_weekly)->toBe(5)
        ->and($repository->keep_monthly)->toBe(3);
});

test('is idempotent for the same server and destination', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $first = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);
    $second = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($first->id)->toBe($second->id)
        ->and(BackupRepository::count())->toBe(1);
});

test('creates a separate repository when the server\'s preferred account changes and leaves the old one', function (): void {
    $user = User::factory()->create();
    $firstDestination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $secondDestination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $old = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $firstDestination);
    $new = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $secondDestination);

    expect($new->id)->not->toBe($old->id)
        ->and(BackupRepository::where('server_id', $server->getKey())->count())->toBe(2)
        ->and(BackupRepository::find($old->id))->not->toBeNull();
});

test('generates and encrypts the repository password', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $raw = DB::table('backup_repositories')->where('id', $repository->id)->first();

    expect($raw->repository_password)->not->toBe($repository->repository_password)
        ->and(Crypt::decryptString($raw->repository_password))->toBe($repository->repository_password)
        ->and(strlen($repository->repository_password))->toBe(48);
});

it('pins the account location onto the repository via the creating hook', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 'b2',
        'endpoint' => 'https://example.com',
        'bucket' => 'my-bucket',
        'region' => 'eu-central-1',
    ]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($repository->driver)->toBe('b2')
        ->and($repository->endpoint)->toBe('https://example.com')
        ->and($repository->bucket)->toBe('my-bucket')
        ->and($repository->region)->toBe('eu-central-1');
});

it('restores a soft-deleted repository with the same id, password, and path', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $originalId = $repository->id;
    $originalPassword = $repository->repository_password;
    $originalPath = $repository->path;

    // Soft delete the repository
    $repository->delete();

    expect(BackupRepository::find($originalId))->toBeNull()
        ->and(BackupRepository::withTrashed()->find($originalId))->not->toBeNull()
        ->and(BackupRepository::withTrashed()->find($originalId)->deleted_at)->not->toBeNull();

    // Re-provision: should restore the soft-deleted row
    $restored = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($restored->id)->toBe($originalId)
        ->and($restored->repository_password)->toBe($originalPassword)
        ->and($restored->path)->toBe($originalPath)
        ->and($restored->deleted_at)->toBeNull()
        ->and(BackupRepository::count())->toBe(1);
});

it('does not create a new row when re-provisioning a soft-deleted repository', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);
    $originalId = $repository->id;

    $repository->delete();

    $restored = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($restored->id)->toBe($originalId)
        ->and(BackupRepository::count())->toBe(1)
        ->and(BackupRepository::withTrashed()->count())->toBe(1);
});

it('creates a new repository with current path prefix after a forgotten (force-deleted) repository', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'path_prefix' => 'test-001',
    ]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);
    $originalId = $repository->id;
    $originalPassword = $repository->repository_password;

    // Force delete the repository
    $repository->forceDelete();

    // Change the destination's path_prefix
    $destination->update(['path_prefix' => 'storvanta']);

    // Create a new repository for the same server and destination
    $newRepository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    expect($newRepository->id)->not->toBe($originalId)
        ->and($newRepository->path)->toBe('storvanta/server-'.$server->getKey())
        ->and($newRepository->repository_password)->not->toBe($originalPassword);
});
