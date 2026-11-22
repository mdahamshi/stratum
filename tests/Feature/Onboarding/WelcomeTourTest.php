<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('opens the tour for a user with null onboarded_at', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::onboarding.welcome-tour')
        ->assertSet('showTour', true);
});

it('does not open the tour for a stamped user', function () {
    $user = User::factory()->create();
    $user->onboarded_at = now();
    $user->save();
    $this->actingAs($user);

    Livewire::test('pages::onboarding.welcome-tour')
        ->assertSet('showTour', false);
});

it('skipTour stamps onboarded_at when null', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::onboarding.welcome-tour')
        ->call('skipTour')
        ->assertSet('showTour', false);

    expect($user->fresh()->onboarded_at)->not->toBeNull();
});

it('finishTour stamps onboarded_at when null and never re-stamps', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::onboarding.welcome-tour')
        ->call('finishTour')
        ->assertSet('showTour', false);

    $first = $user->fresh()->onboarded_at;
    expect($first)->not->toBeNull();

    // replay must not re-stamp
    $user->onboarded_at = $first;
    $user->save();

    Livewire::test('pages::onboarding.welcome-tour')
        ->call('finishTour')
        ->assertSet('showTour', false);

    expect($user->fresh()->onboarded_at->toDateTimeString())
        ->toBe($first->toDateTimeString());
});

it('reopens the tour for a stamped user with tour=1 query param', function () {
    $user = User::factory()->create();
    $user->onboarded_at = now();
    $user->save();
    $this->actingAs($user);

    Livewire::withQueryParams(['tour' => '1'])->test('pages::onboarding.welcome-tour')
        ->assertSet('showTour', true);
});
