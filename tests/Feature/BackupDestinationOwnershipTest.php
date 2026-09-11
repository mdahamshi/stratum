<?php

use App\Enums\BackupDriver;
use App\Models\BackupDestination;
use App\Models\User;
use App\Policies\BackupDestinationPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Tests for BackupDestination ownership, migration, relations, and policy.
 */
it('migration requires non-nullable user_id with FK cascade', function (): void {
    // The migration creates a non-nullable user_id with FK cascade
    // Creating a destination without user_id should fail
    $destination = BackupDestination::factory()->make(['user_id' => null]);

    expect(fn () => $destination->save())->toThrow(QueryException::class);
});

it('User::backupDestinations() returns only owned destinations', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    BackupDestination::factory()->count(3)->create(['user_id' => $user->id]);
    BackupDestination::factory()->count(2)->create(['user_id' => $otherUser->id]);

    $destinations = $user->backupDestinations;
    expect($destinations)->toHaveCount(3);
    $destinations->each(fn ($d) => expect($d->user_id)->toBe($user->id));
});

it('BackupDestination::user() resolves the owner', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    expect($destination->user->id)->toBe($user->id);
});

it('BackupDestination::getDriverEnum() maps driver string to enum', function (): void {
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
    ]);

    expect($destination->getDriverEnum())->toBe(BackupDriver::S3);
});

it('BackupDestinationPolicy: view/update/delete true for owner', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $policy = new BackupDestinationPolicy;

    expect($policy->view($user, $destination))->toBeTrue();
    expect($policy->update($user, $destination))->toBeTrue();
    expect($policy->delete($user, $destination))->toBeTrue();
});

it('BackupDestinationPolicy: view/update/delete false for non-owner', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $policy = new BackupDestinationPolicy;

    expect($policy->view($user, $destination))->toBeFalse();
    expect($policy->update($user, $destination))->toBeFalse();
    expect($policy->delete($user, $destination))->toBeFalse();
});

it('BackupDestinationPolicy: create true for any authenticated user', function (): void {
    $user = User::factory()->create();
    $policy = new BackupDestinationPolicy;

    expect($policy->create($user))->toBeTrue();
});

it('Gate::forUser enforces owner scoping for view', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);

    expect(Gate::forUser($user)->allows('view', $destination))->toBeFalse();
});

it('Gate::forUser enforces owner scoping for update', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);

    expect(Gate::forUser($user)->allows('update', $destination))->toBeFalse();
});

it('Gate::forUser enforces owner scoping for delete', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);

    expect(Gate::forUser($user)->allows('delete', $destination))->toBeFalse();
});

it('destinations cascade delete when owner user is deleted', function (): void {
    $user = User::factory()->create();
    BackupDestination::factory()->count(3)->create(['user_id' => $user->id]);

    $user->delete();

    expect(BackupDestination::where('user_id', $user->id)->count())->toBe(0);
});

it('destinations page scopes to acting user', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    BackupDestination::factory()->count(3)->create(['user_id' => $user->id]);
    BackupDestination::factory()->count(2)->create(['user_id' => $otherUser->id]);

    $this->actingAs($user);

    $component = Livewire::test('pages::backups.destinations');

    $destinations = $component->get('destinations');
    expect($destinations)->toHaveCount(3);
    $destinations->each(fn ($d) => expect($d->user_id)->toBe($user->id));
});

it('destinations page denies edit on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $otherDestination)
        ->assertForbidden();
});

it('destinations page denies delete on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $otherDestination)
        ->assertForbidden();
});
