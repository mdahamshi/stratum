<?php

use App\Models\Application;
use App\Services\StorageDiscovery\ApplicationNaming;
use Illuminate\Support\Collection;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config(['application_naming.words' => ['sunshine']]);
});

it('returns identical labels for two calls with the same facts', function (): void {
    $facts = [
        [
            'container_name' => 'termix-app',
            'slug' => 'termix-app',
            'image' => 'nginx:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'app',
        ],
    ];

    $first = ApplicationNaming::resolve(1, $facts);
    $second = ApplicationNaming::resolve(1, $facts);

    expect($first)->toBe($second);
});

it('names a termix stack with services app, postgres, and redis', function (): void {
    $facts = [
        [
            'container_name' => 'termix-app',
            'slug' => 'termix-app',
            'image' => 'nginx:latest',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'app',
        ],
        [
            'container_name' => 'termix-postgres',
            'slug' => 'termix-postgres',
            'image' => 'postgres:15',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
        [
            'container_name' => 'termix-redis',
            'slug' => 'termix-redis',
            'image' => 'redis:7',
            'compose_project' => 'termix',
            'compose_working_dir' => null,
            'compose_service' => 'redis',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['termix-app'])->toBe('termix-sunshine-app')
        ->and($result['labels']['termix-postgres'])->toBe('termix-sunshine-postgres')
        ->and($result['labels']['termix-redis'])->toBe('termix-sunshine-redis')
        ->and($result['stacks']["termix\0"])->toBe('termix-sunshine');
});

it('names a standalone sentinel fact', function (): void {
    $facts = [
        [
            'container_name' => 'sentinel',
            'slug' => 'sentinel',
            'image' => 'nginx:latest',
            'compose_project' => null,
            'compose_working_dir' => null,
            'compose_service' => null,
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['sentinel'])->toBe('sentinel-sunshine');
});

it('names a compose app whose service equals its stack base', function (): void {
    $facts = [
        [
            'container_name' => 'open-webui',
            'slug' => 'open-webui',
            'image' => 'nginx:latest',
            'compose_project' => 'open-webui',
            'compose_working_dir' => null,
            'compose_service' => 'open-webui',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['labels']['open-webui'])->toBe('open-webui-sunshine');
});

it('names a project with only a database fact using its slug', function (): void {
    $facts = [
        [
            'container_name' => 'dbapp',
            'slug' => 'dbapp',
            'image' => 'postgres:15',
            'compose_project' => 'dbproj',
            'compose_working_dir' => null,
            'compose_service' => 'postgres',
        ],
    ];

    $result = ApplicationNaming::resolve(1, $facts);

    expect($result['stacks']["dbproj\0"])->toBe('dbapp-sunshine');
});

it('maps applications via factsFor', function (): void {
    $app = new Application([
        'container_name' => 'sentinel',
        'slug' => 'sentinel',
        'image' => 'nginx:latest',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'web']],
        'compose_project' => 'proj',
        'compose_working_dir' => '/tmp',
    ]);

    $facts = ApplicationNaming::factsFor(new Collection([$app]));

    expect($facts)->toHaveCount(1)
        ->and($facts[0]['container_name'])->toBe('sentinel')
        ->and($facts[0]['compose_service'])->toBe('web')
        ->and($facts[0]['compose_working_dir'])->toBe('/tmp');
});
