<?php

use App\Models\Application;
use App\Models\Server;
use App\Services\StorageDiscovery\ApplicationNamingBackfill;

it('backfills application names from naming facts', function (): void {
    $server = Server::factory()->create();

    $first = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'termix-app-1',
        'slug' => 'termix',
        'image' => 'termix:latest',
        'compose_project' => 'termix',
        'compose_working_dir' => '/srv/termix',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
        'name' => 'old-name',
    ]);

    $second = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'termix-postgres-1',
        'slug' => 'postgres',
        'image' => 'postgres:16',
        'compose_project' => 'termix',
        'compose_working_dir' => '/srv/termix',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'postgres']],
        'name' => 'old-name',
    ]);

    config(['application_naming.words' => ['sunshine']]);

    app(ApplicationNamingBackfill::class)->run();

    $first->refresh();
    $second->refresh();

    expect($first->name)->toBe('termix-sunshine-app')
        ->and($second->name)->toBe('termix-sunshine-postgres')
        ->and($first->slug)->toBe('termix')
        ->and($first->image)->toBe('termix:latest')
        ->and($second->slug)->toBe('postgres')
        ->and($second->image)->toBe('postgres:16');
});

it('preserves existing name_override during backfill', function (): void {
    $server = Server::factory()->create();

    $first = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'termix-app-1',
        'slug' => 'termix',
        'image' => 'termix:latest',
        'compose_project' => 'termix',
        'compose_working_dir' => '/srv/termix',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
        'name' => 'old-name',
        'name_override' => 'my-custom-name',
    ]);

    config(['application_naming.words' => ['sunshine']]);

    app(ApplicationNamingBackfill::class)->run();

    $first->refresh();

    expect($first->name)->toBe('termix-sunshine-app')
        ->and($first->name_override)->toBe('my-custom-name')
        ->and($first->displayName())->toBe('my-custom-name');
});
