<?php

use App\Models\BackupDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Feature tests for the Backup Destinations page (pages::backups.destinations).
 */
it('renders the destinations page with empty state', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->assertSee('No backup destinations yet')
        ->assertSee('Add your first destination');
});

it('creates a destination with correct fields', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Test S3 Destination')
        ->set('driver', 's3')
        ->set('bucket', 'my-bucket')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repository', 'rest:https://s3.amazonaws.com/my-bucket')
        ->set('repositoryPassword', 'repo-pass')
        ->call('store')
        ->assertSet('showCreateModal', false);

    $destination = BackupDestination::first();

    expect($destination)->not->toBeNull()
        ->and($destination->user_id)->toBe($user->id)
        ->and($destination->name)->toBe('Test S3 Destination')
        ->and($destination->driver)->toBe('s3')
        ->and($destination->bucket)->toBe('my-bucket')
        ->and($destination->region)->toBe('us-east-1')
        ->and($destination->access_key)->toBe('AKIA123')
        ->and($destination->secret_key)->toBe('secret123')
        ->and($destination->repository)->toBe('rest:https://s3.amazonaws.com/my-bucket')
        ->and($destination->repository_password)->toBe('repo-pass');
});

it('edits a destination and updates fields', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Original Name',
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'original-bucket',
        'region' => 'us-east-1',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSet('name', 'Original Name')
        ->assertSet('driver', 's3')
        ->assertSet('bucket', 'original-bucket')
        ->set('name', 'Updated Name')
        ->set('bucket', 'updated-bucket')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('Updated Name')
        ->and($destination->bucket)->toBe('updated-bucket');
});

it('keeps secrets unchanged when keepSecrets is true', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSet('keepSecrets', true)
        ->set('name', 'New Name')
        ->set('bucket', 'new-bucket')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->bucket)->toBe('new-bucket')
        ->and($destination->access_key)->toBe('OLD_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET')
        ->and($destination->repository_password)->toBe('OLD_REPO_PASS');
});

it('overwrites secrets when keepSecrets is false', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('keepSecrets', false)
        ->set('name', 'New Name')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', 'NEW_SECRET')
        ->set('repositoryPassword', 'NEW_REPO_PASS')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('NEW_SECRET')
        ->and($destination->repository_password)->toBe('NEW_REPO_PASS');
});

it('deletes a destination', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'To Delete',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull();
});

it('scopes destinations to the acting user', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    BackupDestination::factory()->count(3)->create(['user_id' => $user->id]);
    BackupDestination::factory()->count(2)->create(['user_id' => $otherUser->id]);

    $component = Livewire::test('pages::backups.destinations');

    // The destinations collection should only contain user's destinations
    $destinations = $component->get('destinations');
    expect($destinations)->toHaveCount(3);
    $destinations->each(fn ($d) => expect($d->user_id)->toBe($user->id));
});

it('denies edit on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $otherDestination)
        ->assertForbidden();
});

it('denies delete on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $otherDestination)
        ->assertForbidden();
});

it('renders create button with data-test attribute', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->assertSeeHtml('data-test="create-destination"');
});

it('renders edit and delete buttons with data-test attributes', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    Livewire::test('pages::backups.destinations')
        ->assertSeeHtml("data-test=\"edit-destination-{$destination->id}\"")
        ->assertSeeHtml("data-test=\"delete-destination-{$destination->id}\"");
});
