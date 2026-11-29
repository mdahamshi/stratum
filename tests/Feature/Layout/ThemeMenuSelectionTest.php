<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('menu binds the store without Alpine', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    foreach (['system', 'light', 'dark'] as $option) {
        $response->assertSee("onclick=\"window.Flux.appearance = '{$option}'\"", false);
        $response->assertSee("theme-check-{$option}", false);
    }

    expect($html)->not->toContain('@click="$flux.appearance');
    expect($html)->not->toContain('x-show="$flux.appearance');
    expect($html)->not->toContain('x-model="$flux.appearance"');
});

test('the seed drives the state attribute pre-paint', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();
    preg_match('/<head>(.*?)<\/head>/s', $html, $matches);

    expect($matches[1] ?? '')->toContain('dataset.appearance');
});
