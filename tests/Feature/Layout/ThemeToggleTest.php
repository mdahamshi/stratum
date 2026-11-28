<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('head partial renders the pre-paint appearance script inside head', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();
    preg_match('/<head>(.*?)<\/head>/s', $html, $matches);

    expect($matches[1] ?? '')->toContain('window.Flux.applyAppearance');
});

test('top bar renders the theme menu trigger with aria-label Theme', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $response->assertSee('aria-label="Theme"', false);
});

test('with no stored preference the html tag still carries class dark', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    expect($response->getContent())->toMatch('/<html[^>]*class="[^"]*\bdark\b[^"]*"/');
});

test('head partial seeds dark appearance for never-chosen users', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();
    preg_match('/<head>(.*?)<\/head>/s', $html, $matches);

    expect($matches[1] ?? '')->toContain("setItem('flux.appearance', 'dark')");
});

test('top bar theme icons use CSS-driven pairing independent of Alpine', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $response->assertSee('size-5 dark:hidden', false);
    $response->assertSee('hidden dark:block', false);
});
