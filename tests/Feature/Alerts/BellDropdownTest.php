<?php

use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('opening lists the 5 most recent alerts in recency order', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $messages = [];
    for ($i = 0; $i < 7; $i++) {
        $messages[] = 'Recent alert '.$i;
        Alert::factory()->create([
            'server_id' => $server->id,
            'message' => 'Recent alert '.$i,
            'created_at' => now()->subMinutes($i),
        ]);
    }

    $this->actingAs($user);

    $expectedOrder = [];
    for ($i = 0; $i < 5; $i++) {
        $expectedOrder[] = 'Recent alert '.$i;
    }

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSeeInOrder($expectedOrder);
});

test('opening sets alerts_seen_at and the badge clears', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now()]);

    $this->actingAs($user);

    expect($user->fresh()->alerts_seen_at)->toBeNull();

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertDontSee('role="status"', false);

    expect($user->fresh()->alerts_seen_at)->not->toBeNull();
});

test('a row links to its server page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now(), 'message' => 'Linked alert']);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee(route('servers.show', $server), false);
});

test('the view-all link targets alerts.index', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee(route('alerts.index'), false);
});

test('the empty state renders with no alerts', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->set('open', true)
        ->assertSee('No new alerts');
});

test('a closed indicator still renders the panel content', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    expect($user->fresh()->alerts_seen_at)->toBeNull();

    Livewire::test('alerts.bell-indicator')
        ->assertSee('No new alerts');

    expect($user->fresh()->alerts_seen_at)->toBeNull();
});
