<?php

use App\Services\Shared\StagedBasenames;
use Tests\TestCase;

uses(TestCase::class);

it('returns destination basenames in order', function (): void {
    $files = [
        ['source' => '/restored/a/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
        ['source' => '/restored/a/docker-compose.yml', 'destination' => '/deploy/compose/docker-compose.yml'],
        ['source' => '/restored/a/override.yaml', 'destination' => '/deploy/compose/override.yaml'],
    ];

    expect(StagedBasenames::derive($files, null))->toBe([
        'compose.yaml',
        'docker-compose.yml',
        'override.yaml',
    ]);
});

it("appends '.env' when \$env is non-null", function (): void {
    $files = [
        ['source' => '/restored/a/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
    ];
    $env = ['source' => '/restored/a/.env', 'destination' => '/deploy/compose/.env'];

    expect(StagedBasenames::derive($files, $env))->toBe([
        'compose.yaml',
        '.env',
    ]);
});

it("omits '.env' when \$env is null", function (): void {
    $files = [
        ['source' => '/restored/a/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
    ];

    expect(StagedBasenames::derive($files, null))->toBe(['compose.yaml']);
});

it('collapses duplicate destination basenames to a single entry', function (): void {
    $files = [
        ['source' => '/restored/a/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
        ['source' => '/restored/b/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
    ];

    expect(StagedBasenames::derive($files, null))->toBe(['compose.yaml']);
});

it('deriveFromPaths returns basenames of plain paths', function (): void {
    expect(StagedBasenames::deriveFromPaths(['/a/compose.yaml', '/b/docker-compose.yml']))->toBe([
        'compose.yaml',
        'docker-compose.yml',
    ]);
});

it('deriveFromPaths dedupes plain paths to their basenames', function (): void {
    expect(StagedBasenames::deriveFromPaths(['/a/compose.yaml', '/b/compose.yaml']))->toBe([
        'compose.yaml',
    ]);
});

it("deriveFromPaths appends '.env' when some path's basename is '.env'", function (): void {
    expect(StagedBasenames::deriveFromPaths(['/a/compose.yaml', '/a/.env']))->toBe([
        'compose.yaml',
        '.env',
    ]);
});

it("deriveFromPaths omits '.env' when no path's basename is '.env'", function (): void {
    expect(StagedBasenames::deriveFromPaths(['/a/compose.yaml']))->toBe(['compose.yaml']);
});

it('deriveFromPaths result is unique', function (): void {
    expect(StagedBasenames::deriveFromPaths(['/a/.env', '/a/.env', '/a/compose.yaml', '/b/compose.yaml']))->toBe([
        '.env',
        'compose.yaml',
    ]);
});
