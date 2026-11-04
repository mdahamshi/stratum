<?php

namespace Tests\Feature\Support;

use App\Models\User;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;

test('formats instant in user timezone', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    $at = CarbonImmutable::parse('2026-01-15 12:00:00', 'UTC');

    expect(LocalTime::format($at, 'Y-m-d H:i', $user))->toBe('2026-01-15 14:00');
});

test('falls back to configured app timezone for null timezone user', function (): void {
    config(['app.timezone' => 'Asia/Tokyo']);

    $user = User::factory()->create(['timezone' => null]);

    $at = CarbonImmutable::parse('2026-01-15 12:00:00', 'UTC');

    expect(LocalTime::format($at, 'Y-m-d H:i', $user))->toBe('2026-01-15 21:00');
});

test('returns null for null instant', function (): void {
    expect(LocalTime::format(null))->toBeNull();
});

test('resolves timezone from authenticated user', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    $this->actingAs($user);

    expect(LocalTime::timezone())->toBe('Asia/Jerusalem');
});
