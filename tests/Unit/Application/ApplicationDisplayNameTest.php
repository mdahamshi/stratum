<?php

use App\Models\Application;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('returns the override when set', function (): void {
    $server = Server::factory()->create();

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'computed-name',
        'name_override' => 'user-override',
    ]);

    expect($application->displayName())->toBe('user-override');
});

it('returns the computed name when override is null', function (): void {
    $server = Server::factory()->create();

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'computed-name',
        'name_override' => null,
    ]);

    expect($application->displayName())->toBe('computed-name');
});

it('returns the computed name when override is empty string', function (): void {
    $server = Server::factory()->create();

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'computed-name',
        'name_override' => '',
    ]);

    expect($application->displayName())->toBe('computed-name');
});
