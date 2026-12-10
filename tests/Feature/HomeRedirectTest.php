<?php

use App\Models\User;

test('guests see the welcome landing page at /', function () {
    $this->get('/')->assertOk()->assertViewIs('welcome');
});

test('authenticated users are redirected from / to the dashboard', function () {
    $this->actingAs(User::factory()->create())
        ->get('/')
        ->assertRedirect(route('dashboard'));
});
