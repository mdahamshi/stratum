<?php

use App\Services\Deploy\DatabaseVolumeNameResolver;

it('uses the explicit declaration name when present', function (): void {
    $resolver = new DatabaseVolumeNameResolver;

    $result = $resolver->resolve('stratum-1-test-project', ['data'], [
        'data' => ['name' => 'immich_postgres_data'],
    ]);

    expect($result)->toBe(['immich_postgres_data']);
});

it('falls back to slug_key when no declaration name', function (): void {
    $resolver = new DatabaseVolumeNameResolver;

    $result = $resolver->resolve('stratum-1-test-project', ['data'], [
        'data' => [],
    ]);

    expect($result)->toBe(['stratum-1-test-project_data']);
});

it('yields the bare key when the slug is empty', function (): void {
    $resolver = new DatabaseVolumeNameResolver;

    $result = $resolver->resolve('', ['data'], []);

    expect($result)->toBe(['data']);
});

it('deduplicates repeated names', function (): void {
    $resolver = new DatabaseVolumeNameResolver;

    $result = $resolver->resolve('slug', ['a', 'b'], [
        'a' => ['name' => 'shared'],
        'b' => ['name' => 'shared'],
    ]);

    expect($result)->toBe(['shared']);
});
