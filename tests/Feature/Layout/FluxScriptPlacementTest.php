<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('flux scripts render at body end after head closes', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    expect($html)->toContain('/flux/flux');

    $headClose = mb_strpos($html, '</head>');
    $bodyClose = mb_strpos($html, '</body>');
    $flux = mb_strpos($html, '/flux/flux');

    expect($headClose)->not->toBeFalse();
    expect($bodyClose)->not->toBeFalse();
    expect($flux)->not->toBeFalse();
    expect($flux)->toBeGreaterThan($headClose);
    expect($flux)->toBeLessThan($bodyClose);
});
