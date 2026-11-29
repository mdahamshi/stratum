<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('theme menu binds the appearance store directly for each option', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    foreach (['system', 'light', 'dark'] as $option) {
        $response->assertSee("\$flux.appearance = '{$option}'", false);
        $response->assertSee("\$flux.appearance === '{$option}'", false);
    }

    expect($html)->not->toContain('x-model="$flux.appearance"');
});

test('the dead radio group binding is gone from the top bar', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $response->assertDontSee('x-model="$flux.appearance"', false);
});
