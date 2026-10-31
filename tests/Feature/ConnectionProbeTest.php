<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\ProxmoxGuestType;
use App\Exceptions\ConnectionProbeFailedException;
use App\Models\HostFact;
use App\Models\Server;
use App\Services\ConnectionProbe;
use Mockery\MockInterface;

function cannedProbeExecutor(
    Server $server,
    int $disconnectCount = 1,
    string $containerSignal = '',
    string $dmiVendor = '',
    string $lsblk = '{"blockdevices":[{"name":"sda","maj:min":"8:0","rm":false,"size":"512.1G","ro":false,"type":"disk","mountpoints":[]},{"name":"sda1","maj:min":"8:1","rm":false,"size":"512G","ro":false,"type":"part","mountpoints":["/"]}]}',
): MockInterface {
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($containerSignal, $dmiVendor, $lsblk): CommandResult {
            return match ($command) {
                'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n"),
                "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1","ApiVersion":"1.46"},"Server":{"Version":"27.1.1","ApiVersion":"1.46","MinAPIVersion":"1.24","Os":"linux","Arch":"amd64"}}'),
                "docker info --format '{{json .}}'" => new CommandResult(0, '{"ID":"XXXX","Containers":3,"Images":12,"Driver":"overlay2","ServerVersion":"27.1.1"}'),
                'df -h' => new CommandResult(0, "Filesystem      Size  Used Avail Use% Mounted on\n/dev/sda1       488G  120G  348G  26% /\n"),
                'lsblk -J' => new CommandResult(0, $lsblk),
                'findmnt -J' => new CommandResult(0, '{"filesystems":[{"target":"/","source":"/dev/sda1","fstype":"ext4","options":"rw,relatime"}]}'),
                ConnectionProbe::CONTAINER_SIGNAL_COMMAND => new CommandResult(0, $containerSignal),
                ConnectionProbe::DMI_VENDOR_COMMAND => new CommandResult(0, $dmiVendor),
                default => new CommandResult(0, ''),
            };
        });

    $executor->shouldReceive('disconnect')
        ->times($disconnectCount)
        ->with($server);

    return $executor;
}

beforeEach(function (): void {
    $this->server = Server::factory()->create();
});

it('writes a HostFact row from canned probe output in a single session', function (): void {
    $executor = cannedProbeExecutor($this->server);

    $fact = (new ConnectionProbe($executor))->probe($this->server);

    $persisted = HostFact::where('server_id', $this->server->id)->firstOrFail();

    expect($persisted->os)->toBe('Linux')
        ->and($persisted->kernel)->toBe('6.8.0-51-generic')
        ->and($persisted->docker_version)->toBe('27.1.1')
        ->and($persisted->disk_layout['df'][0]['mounted_on'])->toBe('/')
        ->and($persisted->disk_layout['lsblk'][0]['name'])->toBe('sda')
        ->and($persisted->disk_layout['findmnt'][0]['target'])->toBe('/')
        ->and($persisted->is_proxmox_guest)->toBeFalse()
        ->and($persisted->proxmox_guest_type)->toBeNull()
        ->and($persisted->proxmox_storage_pools)->toBeNull()
        ->and($persisted->probed_at)->not->toBeNull()
        ->and($fact->id)->toBe($persisted->id);

    expect(HostFact::where('server_id', $this->server->id)->count())->toBe(1);
});

it('calls disconnect exactly once at the end of a successful probe batch', function (): void {
    $executor = cannedProbeExecutor($this->server);

    (new ConnectionProbe($executor))->probe($this->server);

    $executor->shouldHaveReceived('disconnect')->once()->with($this->server);
});

it('updates the existing HostFact row on a second probe run instead of creating a duplicate', function (): void {
    $executor = cannedProbeExecutor($this->server, disconnectCount: 2);

    (new ConnectionProbe($executor))->probe($this->server);
    (new ConnectionProbe($executor))->probe($this->server);

    expect(HostFact::where('server_id', $this->server->id)->count())->toBe(1);
});

it('detects a Proxmox VM guest and writes its facts to the same HostFact row', function (): void {
    $lvmLsblk = '{"blockdevices":[{"name":"vda","maj:min":"252:0","rm":false,"size":"80G","ro":false,"type":"disk","mountpoints":[],"children":[{"name":"vda1","maj:min":"252:1","rm":false,"size":"79.9G","ro":false,"type":"part","mountpoints":[],"children":[{"name":"vg0-root","maj:min":"253:0","rm":false,"size":"40G","ro":false,"type":"lvm","mountpoints":["/"]}]}]}]}';

    $executor = cannedProbeExecutor($this->server, dmiVendor: "QEMU\n", lsblk: $lvmLsblk);

    (new ConnectionProbe($executor))->probe($this->server);

    $persisted = HostFact::where('server_id', $this->server->id)->firstOrFail();

    expect($persisted->is_proxmox_guest)->toBeTrue()
        ->and($persisted->proxmox_guest_type)->toBe(ProxmoxGuestType::VM)
        ->and($persisted->proxmox_storage_pools)->toBe(['vg0'])
        ->and($persisted->disk_layout['lsblk'][0]['name'])->toBe('vda')
        ->and(HostFact::where('server_id', $this->server->id)->count())->toBe(1);
});

it('detects an LXC container via the container signal and stores no DMI-derived pools', function (): void {
    $executor = cannedProbeExecutor($this->server, containerSignal: "lxc\n");

    (new ConnectionProbe($executor))->probe($this->server);

    $persisted = HostFact::where('server_id', $this->server->id)->firstOrFail();

    expect($persisted->is_proxmox_guest)->toBeTrue()
        ->and($persisted->proxmox_guest_type)->toBe(ProxmoxGuestType::LXC)
        ->and($persisted->proxmox_storage_pools)->toBe([]);
});

it('caches Proxmox facts on the server_id row, refreshed only by a fresh probe', function (): void {
    $executor = cannedProbeExecutor($this->server, disconnectCount: 2, dmiVendor: "QEMU\n");

    (new ConnectionProbe($executor))->probe($this->server);
    (new ConnectionProbe($executor))->probe($this->server);

    $persisted = HostFact::where('server_id', $this->server->id)->firstOrFail();

    expect(HostFact::where('server_id', $this->server->id)->count())->toBe(1)
        ->and($persisted->is_proxmox_guest)->toBeTrue()
        ->and($persisted->proxmox_guest_type)->toBe(ProxmoxGuestType::VM);
});

it('runs the Proxmox guest signals inside the same single-session batch', function (): void {
    $commands = [];
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$commands): CommandResult {
            $commands[] = $command;

            return $command === 'findmnt -J'
                ? new CommandResult(0, '{"filesystems":[{"target":"/","source":"/dev/sda1","fstype":"ext4"}]}')
                : new CommandResult(0, '');
        });

    $executor->shouldReceive('disconnect')->with($this->server);

    (new ConnectionProbe($executor))->probe($this->server);

    expect($commands)->toBe([
        'uname -a',
        "docker version --format '{{json .}}'",
        "docker info --format '{{json .}}'",
        'df -h',
        'lsblk -J',
        'findmnt -J',
        ConnectionProbe::CONTAINER_SIGNAL_COMMAND,
        ConnectionProbe::DMI_VENDOR_COMMAND,
    ]);

    $executor->shouldHaveReceived('disconnect')->once()->with($this->server);
});

it('throws ConnectionProbeFailedException when findmnt -J exits non-zero, persists no HostFact, and still disconnects', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            return match ($command) {
                'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n"),
                "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1"}}'),
                "docker info --format '{{json .}}'" => new CommandResult(0, '{}'),
                'df -h' => new CommandResult(0, "Filesystem Size Used Avail Use% Mounted on\n"),
                'lsblk -J' => new CommandResult(0, '{"blockdevices":[]}'),
                'findmnt -J' => new CommandResult(1, ''),
                ConnectionProbe::CONTAINER_SIGNAL_COMMAND => new CommandResult(0, ''),
                ConnectionProbe::DMI_VENDOR_COMMAND => new CommandResult(0, ''),
                default => new CommandResult(0, ''),
            };
        });

    $executor->shouldReceive('disconnect')->once()->with($this->server);

    expect(fn () => (new ConnectionProbe($executor))->probe($this->server))
        ->toThrow(ConnectionProbeFailedException::class);

    expect(HostFact::where('server_id', $this->server->id)->count())->toBe(0);
    $executor->shouldHaveReceived('disconnect')->once()->with($this->server);
});

it('throws ConnectionProbeFailedException when findmnt -J succeeds but filesystems is empty, persists no HostFact, and still disconnects', function (): void {
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command): CommandResult {
            return match ($command) {
                'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n"),
                "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1"}}'),
                "docker info --format '{{json .}}'" => new CommandResult(0, '{}'),
                'df -h' => new CommandResult(0, "Filesystem Size Used Avail Use% Mounted on\n"),
                'lsblk -J' => new CommandResult(0, '{"blockdevices":[]}'),
                'findmnt -J' => new CommandResult(0, '{"filesystems":[]}'),
                ConnectionProbe::CONTAINER_SIGNAL_COMMAND => new CommandResult(0, ''),
                ConnectionProbe::DMI_VENDOR_COMMAND => new CommandResult(0, ''),
                default => new CommandResult(0, ''),
            };
        });

    $executor->shouldReceive('disconnect')->once()->with($this->server);

    expect(fn () => (new ConnectionProbe($executor))->probe($this->server))
        ->toThrow(ConnectionProbeFailedException::class);

    expect(HostFact::where('server_id', $this->server->id)->count())->toBe(0);
    $executor->shouldHaveReceived('disconnect')->once()->with($this->server);
});
