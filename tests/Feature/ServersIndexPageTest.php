<?php

use App\Models\User;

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
        ->assertSee('Backups', false)
        ->assertSee('Settings', false);
});
