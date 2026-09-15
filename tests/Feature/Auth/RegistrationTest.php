<?php

test('registration screen returns 404 when registration is disabled', function () {
    $response = $this->get('/register');

    $response->assertNotFound();
});

test('registration post returns 404 when registration is disabled', function () {
    $response = $this->post('/register', [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertNotFound();
});
