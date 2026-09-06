<?php

use App\Models\Server;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->registerAuthorizationProbe();
});

it('denies another user from viewing, updating, or deleting a server', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $gate = Gate::forUser($other);

    expect($gate->denies('view', $server))->toBeTrue()
        ->and($gate->denies('update', $server))->toBeTrue()
        ->and($gate->denies('delete', $server))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $server))->toThrow(AuthorizationException::class);

    $this->actingAs($other)
        ->get($this->actingUserForProbe('server', $server->id))
        ->assertForbidden();
});

it('allows the owning user to view, update, and delete their server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $gate = Gate::forUser($owner);

    expect($gate->allows('view', $server))->toBeTrue()
        ->and($gate->allows('update', $server))->toBeTrue()
        ->and($gate->allows('delete', $server))->toBeTrue();

    $this->actingAs($owner)
        ->get($this->actingUserForProbe('server', $server->id))
        ->assertOk();
});

it('allows any authenticated user to create a server', function (): void {
    $user = User::factory()->create();

    expect(Gate::forUser($user)->allows('create', Server::class))->toBeTrue();
});
