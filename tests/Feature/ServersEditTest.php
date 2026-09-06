<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\ConnectionException;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\SshServerExecutor;
use Livewire\Livewire;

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
