<?php

use App\Models\Alert;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('a fresh alert on the user\'s server renders badge 1', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now()]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->assertSee('1')
        ->assertSee('role="status"', false);
});

test('an unseen alert older than 7 days still counts (no window)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now()->subDays(10)]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->assertSee('1')
        ->assertSee('role="status"', false);
});

test('after alerts_seen_at is current, no badge renders', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->create(['server_id' => $server->id, 'created_at' => now()->subHour()]);

    $user->alerts_seen_at = now();
    $user->save();

    $this->actingAs($user->fresh());

    Livewire::test('alerts.bell-indicator')
        ->assertDontSee('role="status"', false);
});

test('an alert on another user\'s server never counts', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $other->id]);
    Alert::factory()->create(['server_id' => $otherServer->id, 'created_at' => now()]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->assertDontSee('role="status"', false);
});

test('eleven unseen alerts render 9+', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    Alert::factory()->count(11)->create(['server_id' => $server->id, 'created_at' => now()]);

    $this->actingAs($user);

    Livewire::test('alerts.bell-indicator')
        ->assertSee('9+')
        ->assertSee('role="status"', false);
});

test('visiting the alerts page sets alerts_seen_at', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    expect($user->fresh()->alerts_seen_at)->toBeNull();

    $this->get(route('alerts.index'))->assertOk();

    expect($user->fresh()->alerts_seen_at)->not->toBeNull();
});
