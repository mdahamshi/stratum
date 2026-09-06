<?php

use App\Models\User;
use App\Models\UserClassificationCorrection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->registerAuthorizationProbe();
});

it('denies another user from viewing, updating, or deleting a classification correction', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $correction = UserClassificationCorrection::factory()->create(['user_id' => $owner->id]);

    $gate = Gate::forUser($other);

    expect($gate->denies('view', $correction))->toBeTrue()
        ->and($gate->denies('update', $correction))->toBeTrue()
        ->and($gate->denies('delete', $correction))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $correction))->toThrow(AuthorizationException::class);

    $this->actingAs($other)
        ->get($this->actingUserForProbe('user-classification-correction', $correction->id))
        ->assertForbidden();
});

it('allows the owning user to view their classification correction', function (): void {
    $owner = User::factory()->create();
    $correction = UserClassificationCorrection::factory()->create(['user_id' => $owner->id]);

    expect(Gate::forUser($owner)->allows('view', $correction))->toBeTrue();

    $this->actingAs($owner)
        ->get($this->actingUserForProbe('user-classification-correction', $correction->id))
        ->assertOk();
});
