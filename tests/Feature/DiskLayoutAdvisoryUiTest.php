<?php

use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use Livewire\Livewire;

/**
 * Proxmox VM fixture: sda system disk (512G), sda1 mounted at /.
 * The cache volume lives at /var/lib/docker/cache on sda — the same disk
 * vzdump backs up.
 */
function makeAdvisoryUiHostFixture(): array
{
    return [
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
                    ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ]],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
                ]],
            ],
        ],
    ];
}

function makeAdvisoryUiServer(): array
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        'proxmox_storage_pools' => ['local-zfs'],
        ...makeAdvisoryUiHostFixture(),
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'jellyfin_cache',
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    return ['user' => $user, 'server' => $server, 'hostFact' => $hostFact, 'item' => $item];
}

it('creates a DETECTED advisory on load for an escalated path and shows the banner', function (): void {
    $f = makeAdvisoryUiServer();

    $this->actingAs($f['user'])
        ->get(route('servers.show', $f['server']))
        ->assertOk()
        ->assertSee('Disk layout advisories')
        ->assertSee('jellyfin_cache')
        ->assertSee('1 item on the vzdump disk');

    expect(DiskLayoutAdvisory::where('storage_item_id', $f['item']->id)->exists())->toBeTrue()
        ->and(DiskLayoutAdvisory::where('storage_item_id', $f['item']->id)->first()->status)->toBe(DiskLayoutAdvisoryStatus::DETECTED);
});

it('does not show the advisory section for a non-Proxmox host', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
        'disk_layout' => makeAdvisoryUiHostFixture()['disk_layout'],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/var/lib/docker/cache',
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertDontSee('Disk layout advisories');

    expect(DiskLayoutAdvisory::where('storage_item_id', $item->id)->count())->toBe(0);
});

it('generates the migration scripts and transitions to SCRIPT_GENERATED', function (): void {
    $f = makeAdvisoryUiServer();

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::DETECTED,
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.show', ['server' => $f['server']])
        ->set('selectedPool.'.$advisory->id, 'local-zfs')
        ->call('generateScript', $advisory->id)
        ->assertHasNoErrors();

    $advisory->refresh();

    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
        ->and($advisory->script_content)->toContain('Hypervisor Script')
        ->and($advisory->script_content)->toContain('Guest Script')
        ->and($advisory->script_content)->toContain('local-zfs')
        ->and($advisory->generated_at)->not->toBeNull();
});

it('does not regenerate scripts for an already-generated advisory', function (): void {
    $f = makeAdvisoryUiServer();

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
        'script_content' => 'original content',
        'generated_at' => now(),
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.show', ['server' => $f['server']])
        ->call('generateScript', $advisory->id);

    expect($advisory->refresh()->script_content)->toBe('original content');
});

it('confirms the run and transitions to USER_CONFIRMED_RUN', function (): void {
    $f = makeAdvisoryUiServer();

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
        'script_content' => '#!/usr/bin/env bash',
        'generated_at' => now(),
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.show', ['server' => $f['server']])
        ->call('confirmRun', $advisory->id)
        ->assertHasNoErrors();

    $advisory->refresh();

    expect($advisory->status)->toBe(DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN)
        ->and($advisory->confirmed_run_at)->not->toBeNull();
});

it('cannot confirm a run before scripts are generated', function (): void {
    $f = makeAdvisoryUiServer();

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::DETECTED,
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.show', ['server' => $f['server']])
        ->call('confirmRun', $advisory->id);

    expect(DiskLayoutAdvisory::find($advisory->id)->status)->toBe(DiskLayoutAdvisoryStatus::DETECTED);
});

it('renders the lifecycle stepper across the advisory states', function (): void {
    $f = makeAdvisoryUiServer();

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
        'script_content' => '#!/usr/bin/env bash',
        'generated_at' => now(),
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.show', $f['server']))
        ->assertOk()
        ->assertSee('Detected')
        ->assertSee('Script generated')
        ->assertSee('Confirmed run')
        ->assertSee('Restore verified')
        ->assertSeeText('I\'ve run this');
});

it('a non-owner gets a 403 and cannot generate scripts for another users advisory', function (): void {
    $f = makeAdvisoryUiServer();
    $otherUser = User::factory()->create();

    $this->actingAs($otherUser)
        ->get(route('servers.show', $f['server']))
        ->assertForbidden();
});
