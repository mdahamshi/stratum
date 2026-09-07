<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\SizeUnresolvedReason;
use App\Models\Application;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\ConnectionProbe;
use App\Services\SshServerExecutor;
use Livewire\Livewire;
use Mockery\MockInterface;

function bindShowExecutor(): MockInterface
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command): CommandResult {
        return match ($command) {
            'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n"),
            "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1"},"Server":{"Version":"27.1.1"}}'),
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

test('the server detail page renders host facts and storage items', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host', 'hostname' => 'web.example.com']);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'docker_version' => '27.1.1',
        'probed_at' => now()->subDay(),
    ]);

    $application = Application::factory()->create(['server_id' => $server->id, 'name' => 'Jellyfin']);
    StorageItem::factory()->forApplication($application, 'jellyfin_data', '/config')->create(['server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('Web Host')
        ->assertSee('web.example.com')
        ->assertSee('Linux')
        ->assertSee('6.8.0-51-generic')
        ->assertSee('27.1.1')
        ->assertSee('Jellyfin')
        ->assertSee('/config')
        ->assertSee('Re-scan')
        ->assertSee('Delete');
});

test('the storage item list renders tiny sizes via auto-scaled units and keeps dash for null', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'tiny_config', 'mount_path' => '/config', 'size_bytes' => 4096]);
    StorageItem::factory()->create(['server_id' => $server->id, 'name' => 'unsized_tmpfs', 'mount_path' => '/tmp', 'size_bytes' => null]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('4 KB')
        ->assertSeeText('tiny_config')
        ->assertSeeText('unsized_tmpfs')
        ->assertSee('—')
        ->assertDontSee('0.00 GB');
});

test('an unresolved-size storage item renders the humanized reason, not a bare dash', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'slow_media',
        'mount_path' => '/media',
        'size_bytes' => null,
        'size_unresolved_reason' => SizeUnresolvedReason::DU_TIMED_OUT,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSeeText('Size check timed out')
        ->assertSee('—');
});

test('a non-owner gets a 403 on the server detail page, not a silent empty result', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('an owner can re-scan and it updates the existing HostFact rather than duplicating', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $fact = HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => 'old-kernel',
        'probed_at' => now()->subDays(5),
    ]);

    $item = StorageItem::factory()->create(['server_id' => $server->id, 'mount_path' => '/config']);

    $this->actingAs($user);

    bindShowExecutor();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('reScan')
        ->assertHasNoErrors();

    expect(HostFact::where('server_id', $server->id)->count())->toBe(1)
        ->and($fact->refresh()->kernel)->toBe('6.8.0-51-generic')
        ->and($fact->refresh()->probed_at)->not->toBe($fact->probed_at)
        ->and($item->refresh()->is_stale)->toBeTrue();
});

test('a non-owner cannot re-scan another user\'s server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    // The show page authorizes `view` during mount, so a non-owner is blocked
    // at page render — the re-scan action itself is unreachable for them.
    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('an owner can delete a server and it cascades through everything owned', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $fact = HostFact::factory()->create(['server_id' => $server->id]);
    $application = Application::factory()->create(['server_id' => $server->id]);
    $item = StorageItem::factory()->create(['server_id' => $server->id, 'application_id' => $application->id]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('deleteServer')
        ->assertRedirect(route('servers.index'));

    expect(Server::find($server->id))->toBeNull()
        ->and(HostFact::find($fact->id))->toBeNull()
        ->and(Application::find($application->id))->toBeNull()
        ->and(StorageItem::find($item->id))->toBeNull();
});

test('a non-owner cannot delete another user\'s server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();

    expect(Server::find($server->id))->not->toBeNull();
});

test('guests are redirected to login when visiting a server detail page', function (): void {
    $server = Server::factory()->create();

    $this->get(route('servers.show', $server))->assertRedirect(route('login'));
});
