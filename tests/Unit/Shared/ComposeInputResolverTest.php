<?php

use App\Services\Shared\ComposeInputResolver;
use Tests\TestCase;

uses(TestCase::class);

it('restoredPath joins restoredRoot with manifestPath stripping leading slash', function (): void {
    $resolver = new ComposeInputResolver;

    expect($resolver->restoredPath('/restored/root', 'compose.yaml'))->toBe('/restored/root/compose.yaml')
        ->and($resolver->restoredPath('/restored/root', '/compose.yaml'))->toBe('/restored/root/compose.yaml')
        ->and($resolver->restoredPath('/restored/root', 'sub/dir/compose.yaml'))->toBe('/restored/root/sub/dir/compose.yaml')
        ->and($resolver->restoredPath('/restored/root', '/sub/dir/compose.yaml'))->toBe('/restored/root/sub/dir/compose.yaml')
        ->and($resolver->restoredPath('/restored/root', '.env'))->toBe('/restored/root/.env')
        ->and($resolver->restoredPath('/restored/root', '/.env'))->toBe('/restored/root/.env');
});

it('files maps each source to composeDir/basename(source) and skips .env', function (): void {
    $resolver = new ComposeInputResolver;

    $result = $resolver->files('/deploy/compose', [
        '/restored/root/compose.yaml',
        '/restored/root/docker-compose.yml',
        '/restored/root/.env',
        '/restored/root/sub/override.yaml',
    ]);

    expect($result)->toBe([
        ['source' => '/restored/root/compose.yaml', 'destination' => '/deploy/compose/compose.yaml'],
        ['source' => '/restored/root/docker-compose.yml', 'destination' => '/deploy/compose/docker-compose.yml'],
        ['source' => '/restored/root/sub/override.yaml', 'destination' => '/deploy/compose/override.yaml'],
    ]);
});

it('files preserves order of sources', function (): void {
    $resolver = new ComposeInputResolver;

    $result = $resolver->files('/deploy/compose', [
        '/restored/root/third.yaml',
        '/restored/root/first.yaml',
        '/restored/root/second.yaml',
    ]);

    expect(array_column($result, 'destination'))->toBe([
        '/deploy/compose/third.yaml',
        '/deploy/compose/first.yaml',
        '/deploy/compose/second.yaml',
    ]);
});

it('env returns the .env destination for a given composeDir and source', function (): void {
    $resolver = new ComposeInputResolver;

    $result = $resolver->env('/deploy/compose', '/restored/root/.env');

    expect($result)->toBe([
        'source' => '/restored/root/.env',
        'destination' => '/deploy/compose/.env',
    ]);
});
