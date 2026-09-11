<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\ConnectionProbe;
use App\Services\SshServerExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

/**
 * Feature tests for the preferred backup destination picker on server forms.
 */
function bindServingExecutorForPicker(): MockInterface
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command): CommandResult {
        return match ($command) {
            'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic x86_64 GNU/Linux\n"),
            "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1"},"Server":{"Version":"27.1.1","ApiVersion":"1.46","Os":"linux","Arch":"amd64"}}'),
            "docker info --format '{{json .}}'" => new CommandResult(0, '{"ID":"XXXX","Driver":"overlay2"}'),
            'df -h' => new CommandResult(0, "Filesystem      Size  Used Avail Use% Mounted on\n/dev/sda1       488G  120G  348G  26% /\n"),
            'lsblk -J' => new CommandResult(0, '{"blockdevices":[{"name":"sda","maj:min":"8:0","rm":false,"size":"512.1G","ro":false,"type":"disk","mountpoints":[]}]}'),
            'findmnt -J' => new CommandResult(0, '{"filesystems":[{"target":"/","source":"/dev/sda1","fstype":"ext4","options":"rw,relatime"}]}'),
            ConnectionProbe::CONTAINER_SIGNAL_COMMAND => new CommandResult(0, ''),
            ConnectionProbe::DMI_VENDOR_COMMAND => new CommandResult(0, ''),
            'docker ps -q' => new CommandResult(0, ''),
            default => new CommandResult(0, ''),
        };
    });

    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');

    app()->instance(SshServerExecutor::class, $executor);

    return $executor;
}

/**
 * @return array{0: User, 1: UserSshKey}
 */
function userWithKeyForPicker(): array
{
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    return [$user, $key];
}

it('persists a preferred backup destination on server create', function (): void {
    [$user, $key] = userWithKeyForPicker();
    $this->actingAs($user);
    bindServingExecutorForPicker();

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 2222)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->set('preferred_backup_destination_id', (string) $destination->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $server = Server::where('name', 'Web Host')->firstOrFail();
    expect($server->preferred_backup_destination_id)->toBe($destination->id);
});

it('leaves preferred destination null on create when not chosen', function (): void {
    [$user, $key] = userWithKeyForPicker();
    $this->actingAs($user);
    bindServingExecutorForPicker();

    BackupDestination::factory()->create(['user_id' => $user->id]);

    Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 2222)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $key->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $server = Server::where('name', 'Web Host')->firstOrFail();
    expect($server->preferred_backup_destination_id)->toBeNull();
});

it('only offers the acting user\'s destinations in the create picker', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    BackupDestination::factory()->create(['user_id' => $user->id]);
    BackupDestination::factory()->create(['user_id' => $otherUser->id]);

    $component = Livewire::test('pages::servers.create');
    $destinations = $component->get('userDestinations');

    expect($destinations)->toHaveCount(1)
        ->and($destinations->first()->user_id)->toBe($user->id);
});

it('loads the preferred destination into the edit form and persists changes', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $original = BackupDestination::factory()->create(['user_id' => $user->id]);
    $replacement = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Existing Host',
        'hostname' => 'existing.example.com',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'preferred_backup_destination_id' => $original->id,
    ]);

    Livewire::test('pages::servers.edit', ['server' => $server])
        ->assertSet('preferred_backup_destination_id', (string) $original->id)
        ->set('preferred_backup_destination_id', (string) $replacement->id)
        ->call('update')
        ->assertHasNoErrors();

    expect($server->refresh()->preferred_backup_destination_id)->toBe($replacement->id);
});

it('only offers the acting user\'s destinations in the edit picker', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    BackupDestination::factory()->create(['user_id' => $user->id]);
    BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $component = Livewire::test('pages::servers.edit', ['server' => $server]);
    $destinations = $component->get('userDestinations');

    expect($destinations)->toHaveCount(1)
        ->and($destinations->first()->user_id)->toBe($user->id);
});
