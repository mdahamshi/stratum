<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshServerExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * GF-23c — empty-state "Add new destination" modal on the server create/edit
 * pages. The modal reuses `pages.backups.partials.destination-form` and its
 * store action auto-selects the new destination as
 * `preferred_backup_destination_id`.
 *
 * Selectors asserted below (grep counts on the blades at implementation —
 * a 0 count on a selector introduced here is a bug):
 * - data-test="server-add-new-destination": 1 per server blade (create, edit)
 * - data-test="server-confirm-create-destination": 1 per server blade
 * - data-test="server-preferred-destination": 1 per server blade (pre-existing
 *   select, asserted unchanged in both empty and non-empty states)
 */
it('shows the add-new-destination button on the create page when no destinations exist', function (): void {
    $user = User::factory()->create();
    UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::servers.create')
        ->assertSee('data-test="server-add-new-destination"', false)
        ->assertSee('data-test="server-confirm-create-destination"', false)
        ->assertSee('data-test="server-preferred-destination"', false);
});

it('hides the add-new-destination button on the create page when destinations exist', function (): void {
    $user = User::factory()->create();
    UserSshKey::factory()->create(['user_id' => $user->id]);
    BackupDestination::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::servers.create')
        ->assertDontSee('data-test="server-add-new-destination"', false)
        ->assertDontSee('data-test="server-confirm-create-destination"', false)
        ->assertSee('data-test="server-preferred-destination"', false)
        ->assertSee('data-test="server-destination-option"', false);
});

it('creates a destination from the create page and auto-selects it as the preferred destination', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->with(Mockery::any(), 'true')->andReturn(new CommandResult(0, ''));
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);
    Queue::fake();

    $component = Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 2222)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        // Force the pre-condition: nothing preferred yet.
        ->assertSet('preferred_backup_destination_id', '')
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        // `name` now owns the destination name; the server name is stashed.
        ->set('name', 'Primary S3')
        ->set('driver', 's3')
        ->set('bucket', 'my-bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'password123')
        ->set('repository', 'rest:https://s3.example.com/bucket/path')
        ->call('store')
        ->assertHasNoErrors();

    $destination = BackupDestination::where('name', 'Primary S3')->firstOrFail();

    // Pinned to the new id — deleting the auto-select line flips both.
    $component->assertSet('preferred_backup_destination_id', (string) $destination->id)
        // The server name typed before opening the modal survives the shared `name` binding.
        ->assertSet('name', 'Web Host');

    $component->call('save')->assertHasNoErrors()->assertRedirect();

    expect(Server::where('name', 'Web Host')->firstOrFail()->preferred_backup_destination_id)->toBe($destination->id);
});

it('shows the add-new-destination button on the edit page when no destinations exist', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->assertSee('data-test="server-add-new-destination"', false)
        ->assertSee('data-test="server-confirm-create-destination"', false)
        ->assertSee('data-test="server-preferred-destination"', false);
});

it('hides the add-new-destination button on the edit page when destinations exist', function (): void {
    $user = User::factory()->create();
    BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->assertDontSee('data-test="server-add-new-destination"', false)
        ->assertDontSee('data-test="server-confirm-create-destination"', false)
        ->assertSee('data-test="server-preferred-destination"', false)
        ->assertSee('data-test="server-destination-option"', false);
});

it('creates a destination from the edit page and auto-selects it as the preferred destination', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Existing Host',
        'hostname' => 'existing.example.com',
    ]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.edit', ['server' => $server])
        // Force the pre-condition: nothing preferred yet.
        ->assertSet('preferred_backup_destination_id', '')
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        ->set('name', 'Edit Flow S3')
        ->set('driver', 's3')
        ->set('bucket', 'my-bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'password123')
        ->set('repository', 'rest:https://s3.example.com/bucket/path')
        ->call('store')
        ->assertHasNoErrors();

    $destination = BackupDestination::where('name', 'Edit Flow S3')->firstOrFail();

    // Pinned to the new id — deleting the auto-select line flips both.
    $component->assertSet('preferred_backup_destination_id', (string) $destination->id)
        ->assertSet('name', 'Existing Host');

    $component->call('update')->assertHasNoErrors();

    expect($server->refresh()->preferred_backup_destination_id)->toBe($destination->id);
});

it('restores stashed server name on validation failure from the create page', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        // Force the pre-condition: nothing preferred yet, and stash the server name
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        // Set an invalid name (empty) in the modal
        ->set('name', '')
        // Call store with invalid data - validation should fail
        ->call('store');

    $component->assertHasErrors(['name']);

    // The stashed server name should have been restored
    $component->assertSet('name', 'Web Host');

    $component->call('closeAddDestinationModal')->assertSet('showAddDestinationModal', false);
});

it('restores stashed server name on validation failure from the edit page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Existing Host', 'hostname' => 'existing.example.com']);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.edit', ['server' => $server])
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        // Set an invalid name (empty) in the modal
        ->set('name', '')
        // Call store with invalid data - validation should fail
        ->call('store');

    $component->assertHasErrors(['name']);

    // The stashed server name should have been restored
    $component->assertSet('name', 'Existing Host');

    $component->call('closeAddDestinationModal')->assertSet('showAddDestinationModal', false);
});

it('rejects a RustFS destination with a blank endpoint from the server create modal', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        ->set('name', 'RustFS Blank Endpoint')
        ->set('driver', 'rustfs')
        ->set('endpoint', '')
        ->set('bucket', 'stratum')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'password123')
        ->call('store');

    $component->assertHasErrors(['endpoint']);

    expect(BackupDestination::where('name', 'RustFS Blank Endpoint')->exists())->toBeFalse();
});

it('accepts a complete RustFS destination from the server create modal', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->call('openAddDestinationModal')
        ->assertSet('showAddDestinationModal', true)
        ->set('name', 'RustFS Complete')
        ->set('driver', 'rustfs')
        ->set('endpoint', 'http://mmd.l:9000')
        ->set('bucket', 'stratum')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'password123')
        ->call('store')
        ->assertHasNoErrors();

    $destination = BackupDestination::where('name', 'RustFS Complete')->firstOrFail();

    expect($destination->endpoint)->toBe('http://mmd.l:9000');
    expect(BackupDestination::where('name', 'RustFS Complete')->exists())->toBeTrue();
});
