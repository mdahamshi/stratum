<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Exceptions\ConnectionException;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\SshServerExecutor;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

function createUserWithKeyForEdit(): array
{
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    return [$user, $key];
}

test('an owner can edit a server and the changes persist', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Old Name',
        'hostname' => 'old.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $this->actingAs($user);

    // Renaming only — no connectivity change, so the tester is never invoked.
    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'New Name')
        ->set('hostname', 'old.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $server->ssh_key_id)
        ->call('update')
        ->assertHasNoErrors()
        ->assertRedirect(route('servers.show', $server));

    expect($server->refresh()->name)->toBe('New Name')
        ->and($server->hostname)->toBe('old.example.com');

    // Audit log assertion
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_UPDATE->value,
        'resource_type' => Server::class,
        'resource_id' => $server->id,
        'resource_label' => 'New Name',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('editing a server skips the connectivity check when credentials are unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $this->actingAs($user);

    // A ConnectionException from execute would prove the tester ran; since the
    // key/host/port/user are unchanged it must never be called, so the mock
    // throws if invoked and the update still succeeds.
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new ConnectionException('must not run'));
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Renamed')
        ->set('hostname', 'host.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $server->ssh_key_id)
        ->call('update')
        ->assertHasNoErrors();

    expect($server->refresh()->name)->toBe('Renamed');
});

test('editing an owner name change invalidates nothing and bad input is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Original']);

    $this->actingAs($user);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', '')
        ->set('hostname', '')
        ->set('ssh_port', 99999)
        ->set('ssh_user', '')
        ->call('update')
        ->assertHasErrors(['name', 'hostname', 'ssh_port', 'ssh_user']);

    expect($server->refresh()->name)->toBe('Original');
});

test('editing a server with changed credentials re-runs the connectivity check before saving', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->with(Mockery::any(), 'true')
        ->andReturn(new CommandResult(0, ''));
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'new.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $server->ssh_key_id)
        ->call('update')
        ->assertHasNoErrors();

    expect($server->refresh()->hostname)->toBe('new.example.com');

    // Audit log assertion
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_UPDATE->value,
        'resource_type' => Server::class,
        'resource_id' => $server->id,
        'resource_label' => 'Name',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('switching to a different ssh key re-runs the connectivity check and persists the new key', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $replacement = UserSshKey::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->with(Mockery::any(), 'true')
        ->andReturn(new CommandResult(0, ''));
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'host.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $replacement->id)
        ->call('update')
        ->assertHasNoErrors();

    expect($server->refresh()->ssh_key_id)->toBe($replacement->id);
});

test('editing a server with changed credentials that fail to connect is rejected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->with(Mockery::any(), 'true')
        ->andThrow(new ConnectionException('refused'));
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'new.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $server->ssh_key_id)
        ->call('update')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger');

    expect($server->refresh()->hostname)->toBe('host.example.com');
});

test("another user's ssh key cannot be assigned when editing a server", function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
    ]);

    $foreignKey = UserSshKey::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'new.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $foreignKey->id)
        ->call('update')
        ->assertHasErrors(['ssh_key_id']);

    expect($server->refresh()->hostname)->toBe('host.example.com');
});

test('a non-owner cannot edit another user\'s server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Original']);

    // The edit page authorizes `update` during mount, so a non-owner is blocked
    // at page render — the update action is unreachable for them.
    $this->actingAs(User::factory()->create())
        ->get(route('servers.edit', $server))
        ->assertForbidden();

    expect($server->refresh()->name)->toBe('Original');
});

test('guests are redirected to login when editing a server', function (): void {
    $server = Server::factory()->create();

    $this->get(route('servers.edit', $server))->assertRedirect(route('login'));
});

test('edit page with server key renders view public key affordance', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'ssh_key_id' => $key->id,
    ]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.edit', ['server' => $server]);

    // Key is pre-selected from server
    expect($component->get('ssh_key_id'))->toBe((string) $key->id);

    // Affordance rendered
    $component->assertSee('View public key', false)
        ->assertSee('data-test="view-public-key"', false);

    assertElementHasClass($component->html(), 'view-public-key', 'border-zinc-200');
    assertElementLacksClass($component->html(), 'view-public-key', 'bg-transparent');

    // Invoke affordance -> modal shows public key
    $component->call('viewPublic')
        ->assertSee($key->public_key, false)
        ->assertSee('data-test="viewed-public-key"', false)
        ->assertSee('data-test="copy-viewed-key"', false);

    // Private key must NOT be in response
    $component->assertDontSee($key->private_key, false);
});

test('edit page selection reactivity: switching keys updates viewed public key', function (): void {
    $user = User::factory()->create();
    $key1 = UserSshKey::factory()->create(['user_id' => $user->id, 'label' => 'Key One']);
    $key2 = UserSshKey::factory()->create(['user_id' => $user->id, 'label' => 'Key Two']);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'ssh_key_id' => $key1->id,
    ]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.edit', ['server' => $server]);

    // View first key
    $component->call('viewPublic')
        ->assertSee($key1->public_key, false)
        ->assertDontSee($key2->public_key, false);

    // Switch to second key
    $component->set('ssh_key_id', $key2->id)
        ->call('viewPublic')
        ->assertSee($key2->public_key, false)
        ->assertDontSee($key1->public_key, false);
});

test('edit page ownership: forged foreign key id renders no key material', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'ssh_key_id' => $key->id,
    ]);
    [$_, $otherUsersKey] = createUserWithKeyForEdit();
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('ssh_key_id', $otherUsersKey->id);

    // Affordance not rendered because key doesn't resolve in activeKeys
    $component->assertDontSee('View public key', false)
        ->assertDontSee('data-test="view-public-key"', false);

    // Even if we call viewPublic directly, nothing happens (early return)
    $component->call('viewPublic')
        ->assertDontSee($otherUsersKey->public_key, false)
        ->assertDontSee($otherUsersKey->private_key, false);
});

test('deleting a server logs an audit entry', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'To Delete',
        'ssh_key_id' => $key->id,
    ]);

    $this->actingAs($user);

    // Mock executor for the delete action (which doesn't need SSH but the component might need it)
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('deleteServerName', 'To Delete')
        ->set('acknowledgeRemoteDeletion', true)
        ->call('deleteServer')
        ->assertRedirect(route('servers.index'));

    expect(Server::find($server->id))->toBeNull();

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_DELETE->value,
        'resource_type' => Server::class,
        'resource_id' => $server->id,
        'resource_label' => 'To Delete',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('provisions the repository after the preferred destination is saved', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'path_prefix' => 'backups',
    ]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'ssh_key_id' => $key->id,
        'preferred_backup_destination_id' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'host.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->set('preferred_backup_destination_id', $destination->id)
        ->call('update')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('backup_repositories', [
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
        'path' => 'backups/server-'.$server->getKey(),
    ]);
});

test('assignment persists when repository provisioning fails', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Name',
        'hostname' => 'host.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'ssh_key_id' => $key->id,
        'preferred_backup_destination_id' => null,
    ]);

    $this->actingAs($user);

    $mock = Mockery::mock(BackupRepositoryProvisioner::class);
    $mock->shouldReceive('forServerAndDestination')->andThrow(new RuntimeException('provision boom'));
    app()->instance(BackupRepositoryProvisioner::class, $mock);

    Log::spy();

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->set('name', 'Name')
        ->set('hostname', 'host.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->set('preferred_backup_destination_id', $destination->id)
        ->call('update')
        ->assertHasNoErrors();

    expect($server->refresh()->preferred_backup_destination_id)->toBe($destination->id);

    Log::shouldHaveReceived('error')->once();
});
