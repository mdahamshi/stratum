<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('sidebar element has opaque dark background on mobile overlay', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    // Extract the <ui-sidebar ...> tag's class attribute region to scope assertions
    // to the sidebar element only (the body tag also carries dark:bg-midnight-navy).
    // The Flux <flux:sidebar> component renders as <ui-sidebar> in the HTML.
    // Note: we must match <ui-sidebar followed by space or >, not <ui-sidebar-toggle>
    $html = $response->getContent();

    // Find the ui-sidebar opening tag (not ui-sidebar-toggle) and extract its class attribute
    preg_match('/<ui-sidebar(?:\s|>)[^>]*class="([^"]*)"/i', $html, $matches);

    $this->assertNotEmpty($matches, 'ui-sidebar element with class attribute not found in response');
    $sidebarClassAttr = $matches[1];

    // Assert the sidebar element's class attribute contains dark:bg-midnight-navy
    $this->assertStringContainsString(
        'dark:bg-midnight-navy',
        $sidebarClassAttr,
        'Sidebar element class attribute should contain dark:bg-midnight-navy'
    );

    // Assert the sidebar element's class attribute does NOT contain the veil class
    $this->assertStringNotContainsString(
        'bg-white/[0.04]',
        $sidebarClassAttr,
        'Sidebar element class attribute should not contain bg-white/[0.04] veil class'
    );
});

test('sidebar shows shortened commit when app.version is a full SHA', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    config(['app.version' => str_repeat('a', 40)]);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    $this->assertStringContainsString('Version:', $html);
    $this->assertStringContainsString('aaaaaaa', $html);
    $this->assertStringNotContainsString(str_repeat('a', 40), $html);
});
