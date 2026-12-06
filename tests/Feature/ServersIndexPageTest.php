<?php

use App\Enums\ProxmoxGuestType;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

test('guests are redirected to login when visiting servers', function (): void {
    $this->get(route('servers.index'))->assertRedirect(route('login'));
});

test('the servers page shows the no-servers-yet empty state', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('servers.index'))
        ->assertOk()
        ->assertSee('No servers yet')
        ->assertSee('Add your first server')
        ->assertSee('Servers', false);
});

test('the authenticated layout renders the persistent nav sections', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Servers', false)
        ->assertSee('Backup Plans', false)
        ->assertSee('Settings', false);
});

test('the servers list shows only the owning user\'s servers', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $own = Server::factory()->create(['user_id' => $user->id, 'name' => 'My Server', 'hostname' => 'my.example.com']);
    Server::factory()->create(['user_id' => $other->id, 'name' => 'Other Server', 'hostname' => 'other.example.com']);

    HostFact::factory()->create([
        'server_id' => $own->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'docker_version' => '27.1.1',
        'probed_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get(route('servers.index'))
        ->assertOk()
        ->assertSee('My Server')
        ->assertSee('my.example.com')
        ->assertSee('Bare metal', false)
        ->assertSee('1 day ago', false)
        ->assertDontSee('Other Server')
        ->assertDontSee('other.example.com');
});

test('the servers list does not show the no-servers-yet empty state when servers exist', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('servers.index'))
        ->assertOk()
        ->assertDontSee('No servers yet');
});

test('the servers list shows a proxmox badge for a proxmox guest', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Proxmox Host']);

    HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create(['server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('servers.index'))
        ->assertOk()
        ->assertSee('Proxmox Host')
        ->assertSee('Proxmox VM');
});

test('the servers table renders as a horizontally scrollable region', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.index')->html();

    assertScrollRegion($html, 'Servers', 'min-w-[48rem]');

    // The trailing Actions cell pins to the right edge so View stays reachable
    // while the table scrolls horizontally.
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//*[@data-test="view-server-'.$server->id.'"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('the servers list renders the view row action with row-action class', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = Livewire::test('pages::servers.index')->html();

    assertElementHasClass($html, 'view-server-'.$server->id, 'row-action');
});
