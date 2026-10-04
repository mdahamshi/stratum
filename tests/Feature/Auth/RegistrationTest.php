<?php

use App\Models\User;

test('registration screen is reachable when registration is enabled', function () {
    $response = $this->get('/register');

    $response->assertOk()->assertSee('Create an account');
});

test('registering creates the user with its default SSH key and redirects to the dashboard', function () {
    $response = $this->post('/register', [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertRedirect(route('dashboard'));

    // CreateNewUser gives every new user a `default` keypair so the Add Server
    // form can auto-select it — that side effect is part of the registration
    // contract, not an implementation detail.
    $user = User::whereEmail('test@example.com')->first();

    expect($user)->not->toBeNull()
        ->and($user->sshKeys()->where('label', 'default')->exists())->toBeTrue();
});
