<?php

use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('dashboard renders top bar with a Dashboard current crumb', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertSee('data-test="top-bar"', false);
    $response->assertSee('Dashboard');
    $response->assertSee('aria-current="page"', false);
});

test('servers show renders Servers link and server name as aria-current crumb', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $response = $this->get(route('servers.show', $server));

    $response->assertOk();
    $response->assertSee('data-test="top-bar"', false);
    $response->assertSee('Servers');
    $response->assertSee($server->name);
    $response->assertSee('aria-current="page"', false);
});

test('top bar carries user menu button and logout button', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertSee('data-test="user-menu-button"', false);
    $response->assertSee('data-test="logout-button"', false);
});

test('no sidebar menu button remains anywhere', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertDontSee('data-test="sidebar-menu-button"', false);
});

test('top bar and main content share a content-area wrapper excluding the sidebar', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    $doc = new DOMDocument;
    @$doc->loadHTML($html);
    $xpath = new DOMXPath($doc);

    $topBars = $xpath->query('//*[@data-test="top-bar"]');
    expect($topBars->length)->toBeGreaterThan(0);

    $mains = $xpath->query('//*[@data-flux-main]');
    expect($mains->length)->toBeGreaterThan(0);

    $topBar = $topBars->item(0);
    $main = $mains->item(0);

    expect($topBar->parentNode)->toBe($main->parentNode);

    $sidebars = $xpath->query('.//ui-sidebar', $topBar->parentNode);
    expect($sidebars->length)->toBe(0);
});

test('servers create renders exactly one breadcrumbs container', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('servers.create'));
    $response->assertOk();

    $html = $response->getContent();

    $doc = new DOMDocument;
    @$doc->loadHTML($html);
    $xpath = new DOMXPath($doc);

    $breadcrumbs = $xpath->query('//*[@data-flux-breadcrumbs]');
    expect($breadcrumbs->length)->toBe(1);
});
