<?php

use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

it('saves a valid verification memory limit', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'verification_memory_limit' => null,
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('verificationMemoryLimits.'.$application->id, '2g')
        ->call('saveVerificationMemoryLimit', $application->id)
        ->assertHasNoErrors();

    expect($application->refresh()->verification_memory_limit)->toBe('2g');
});

it('saves an empty verification memory limit as null', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'verification_memory_limit' => '2g',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('verificationMemoryLimits.'.$application->id, '')
        ->call('saveVerificationMemoryLimit', $application->id)
        ->assertHasNoErrors();

    expect($application->refresh()->verification_memory_limit)->toBeNull();
});

it('rejects an invalid verification memory limit and leaves the stored value unchanged', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'verification_memory_limit' => '2g',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->set('verificationMemoryLimits.'.$application->id, 'not-a-cap')
        ->call('saveVerificationMemoryLimit', $application->id)
        ->assertHasErrors('verificationMemoryLimits.'.$application->id);

    expect($application->refresh()->verification_memory_limit)->toBe('2g');
});
