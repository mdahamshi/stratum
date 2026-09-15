<?php

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

test('livewire update route carries throttle middleware with named limiter', function () {
    $route = collect(Route::getRoutes()->getRoutes())
        ->first(fn ($route) => str($route->getName())->endsWith('livewire.update'));

    expect($route)->not->toBeNull();

    $middleware = $route->middleware();

    expect($middleware)->toContain('throttle:livewire-update');
});

test('livewire-update rate limiter is registered', function () {
    $request = Request::create('/', 'POST');

    $limiter = RateLimiter::limiter('livewire-update');

    expect($limiter)->not->toBeNull();

    $result = $limiter($request);

    expect($result)->toBeInstanceOf(Limit::class);
});

test('livewire-update rate limiter keys by user id and ip', function () {
    $user = User::factory()->create();
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => $user);

    $limiter = RateLimiter::limiter('livewire-update');
    $result = $limiter($request);

    $key = $result->key;

    expect($key)->toContain($user->getAuthIdentifier());
    expect($key)->toContain($request->ip());
});

test('livewire-update rate limiter falls back to guest key without user', function () {
    $request = Request::create('/', 'POST');
    $request->setUserResolver(fn () => null);

    $limiter = RateLimiter::limiter('livewire-update');
    $result = $limiter($request);

    $key = $result->key;

    expect($key)->toContain('guest');
    expect($key)->toContain($request->ip());
});

test('livewire update endpoint returns 429 when rate limit exceeded', function () {
    RateLimiter::for('livewire-update', function () {
        return Limit::perMinute(2);
    });

    $user = User::factory()->create();

    $this->actingAs($user);

    $payload = [
        'components' => [
            [
                'snapshot' => json_encode([
                    'data' => [],
                    'memo' => ['id' => 'test-component', 'name' => 'test', 'key' => 'test-key'],
                ]),
                'updates' => [],
                'calls' => [],
            ],
        ],
    ];

    $uri = app(HandleRequests::class)->getUpdateUri();

    // Consume the rate limit with two requests (handler fails, but throttle counts them)
    $this->postJson($uri, $payload, ['X-Livewire' => 'true']);
    $this->postJson($uri, $payload, ['X-Livewire' => 'true']);

    // Third request should be throttled — throttle middleware runs before the handler
    $this->postJson($uri, $payload, ['X-Livewire' => 'true'])
        ->assertStatus(429);
});
