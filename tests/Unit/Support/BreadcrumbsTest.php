<?php

use App\Models\Server;
use App\Support\Breadcrumbs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

test('every named route in routes/web.php resolves a non-empty crumb chain', function () {
    collect(Route::getRoutes())
        ->map(fn ($route) => $route->getName())
        ->filter()
        ->unique()
        ->each(fn ($name) => expect(Breadcrumbs::resolve($name))->not->toBeEmpty());
});

test('servers.show resolves link plus current with model name', function () {
    $server = Server::factory()->create();

    $crumbs = Breadcrumbs::resolve('servers.show', ['server' => $server]);

    expect($crumbs)->toHaveCount(2);
    expect((string) $crumbs[0])->toBe('Servers');
    expect($crumbs[0]->url)->not->toBeNull();
    expect((string) $crumbs[1])->toBe($server->name);
    expect($crumbs[1]->current)->toBeTrue();
});
