<?php

use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;

test('appearance timezone is prefilled from the user', function () {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    Livewire::actingAs($user)->test('pages::settings.appearance')
        ->assertSet('timezone', 'Asia/Jerusalem');
});

test('appearance timezone can be saved', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)->test('pages::settings.appearance')
        ->set('timezone', 'Europe/Berlin')
        ->call('updateTimezone')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params) => ($params['slots']['text'] ?? null) === 'Timezone updated.' && ($params['dataset']['variant'] ?? null) === 'success');

    expect($user->refresh()->timezone)->toBe('Europe/Berlin');
});

test('appearance timezone rejects an invalid value', function () {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    Livewire::actingAs($user)->test('pages::settings.appearance')
        ->set('timezone', 'il')
        ->call('updateTimezone')
        ->assertHasErrors(['timezone']);

    expect($user->refresh()->timezone)->toBe('Asia/Jerusalem');
});

test('appearance timezone saves an empty string as null', function () {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    Livewire::actingAs($user)->test('pages::settings.appearance')
        ->set('timezone', '')
        ->call('updateTimezone')
        ->assertHasNoErrors();

    expect($user->refresh()->timezone)->toBeNull();
});

test('appearance timezone preview falls back to app UTC for invalid value', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-15 10:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);

    Livewire::actingAs($user)->test('pages::settings.appearance')
        ->set('timezone', 'il')
        ->assertSeeText('Current time: 2026-01-15 10:00');

    Carbon::setTestNow();
});

test('appearance timezone offers the IANA datalist', function () {
    $user = User::factory()->create();

    $html = Livewire::actingAs($user)->test('pages::settings.appearance')->html();

    expect($html)->toContain('list="timezone-options"')
        ->and($html)->toContain('<datalist id="timezone-options">')
        ->and($html)->toContain('<option value="Asia/Jerusalem">');
});
