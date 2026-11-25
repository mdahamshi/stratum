<?php

use App\Services\Shared\EnvFileEntryResolver;

it('resolves relative env_file paths as passthrough', function (): void {
    expect(EnvFileEntryResolver::resolveEnvFileBasename('.env', []))
        ->toBe(['action' => 'passthrough', 'path' => '.env']);
});

it('resolves absolute env_file paths with a staged basename to a rewrite', function (): void {
    expect(EnvFileEntryResolver::resolveEnvFileBasename('/data/coolify/source/.env', ['.env']))
        ->toBe(['action' => 'rewrite', 'path' => './.env']);
});

it('resolves absolute env_file paths with no staged match as unmatched', function (): void {
    expect(EnvFileEntryResolver::resolveEnvFileBasename('/data/coolify/source/unmatched.env', []))
        ->toBe(['action' => 'unmatched', 'path' => '/data/coolify/source/unmatched.env']);
});

it('drops an unmatched item and unsets the key under a drop terminal', function (): void {
    $service = ['env_file' => ['/abs/unmatched.env']];

    $drop = static fn (string $path): mixed => null;

    $result = EnvFileEntryResolver::resolveServiceEnvFileShared($service, [], $drop);

    expect($result)->not->toHaveKey('env_file');
});

it('retains every item with the key intact under a keep terminal', function (): void {
    $service = ['env_file' => ['/abs/unmatched.env']];

    $keep = static fn (string $path): mixed => $path;

    $result = EnvFileEntryResolver::resolveServiceEnvFileShared($service, [], $keep);

    expect($result['env_file'])->toBe(['/abs/unmatched.env']);
});
