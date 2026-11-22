<?php

use App\Services\Deploy\DeployComposeRewriter;
use Symfony\Component\Yaml\Yaml;

it('rewrites an absolute env_file entry to a staged copy in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => ['.env'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['env_file'])->toBe('./.env');
});

it('drops an absolute env_file entry with no staged match', function (): void {
    $rewriter = new DeployComposeRewriter('/srv/app', []);

    $yamlOnly = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n";
    $resultOnly = $rewriter->rewriteForVerification($yamlOnly, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsedOnly = Yaml::parse($resultOnly);
    expect($parsedOnly['services']['web'])->not->toHaveKey('env_file');

    $yamlMixed = "services:\n  web:\n    image: nginx\n    env_file:\n      - /data/coolify/source/.env\n      - .env\n";
    $resultMixed = $rewriter->rewriteForVerification($yamlMixed, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsedMixed = Yaml::parse($resultMixed);
    expect($parsedMixed['services']['web']['env_file'])->toBe(['.env']);
});

it('lets a relative env_file entry pass through verification mode unchanged', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: .env\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['env_file'])->toBe('.env');
});

it('rewrites an absolute env_file entry to a staged copy on the deploy path', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewrite($yaml, '/path/docker-compose.yml', ['.env']);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['env_file'])->toBe('./.env');
});

it('throws when an absolute env_file entry has no staged match on the deploy path', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    expect(fn () => $rewriter->rewrite($yaml, '/path/docker-compose.yml', []))
        ->toThrow(RuntimeException::class, '/data/coolify/source/.env');
});

it('lets a relative env_file entry pass through the deploy path unchanged', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: .env\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewrite($yaml, '/path/docker-compose.yml', []);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['env_file'])->toBe('.env');
});
