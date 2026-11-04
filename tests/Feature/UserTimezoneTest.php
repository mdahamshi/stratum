<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a user with timezone Asia/Jerusalem returns Asia/Jerusalem', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    expect($user->timezoneOrDefault())->toBe('Asia/Jerusalem');
});

test('a user with null timezone returns the configured app timezone', function (): void {
    config(['app.timezone' => 'Asia/Tokyo']);

    $user = User::factory()->create(['timezone' => null]);

    expect($user->timezoneOrDefault())->toBe('Asia/Tokyo');
});
