<?php

use App\Models\User;

test('expired-session login POST redirects to the login page with the expiry notice', function () {
    $user = User::factory()->create();

    $this->get('/login');
    $token = session()->token();
    session()->flush();

    // Laravel skips CSRF verification while the app environment is "testing".
    // Run this one request as a real app so the stale token actually reaches
    // the CSRF middleware and raises TokenMismatchException.
    $this->app['env'] = 'local';

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
        '_token' => $token,
    ]);

    $response
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', __('Your session has expired. Please log in again.'));
});

test('livewire update requests keep the native 419 recovery', function () {
    $user = User::factory()->create();

    $this->get('/login');
    $token = session()->token();
    session()->flush();

    $this->app['env'] = 'local';

    $response = $this->withHeaders(['X-Livewire' => 'update'])
        ->post('/login', [
            'email' => $user->email,
            'password' => 'password',
            '_token' => $token,
        ]);

    $response->assertStatus(419);
});
