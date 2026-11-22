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

it('resolves an object-form env_file entry on both paths', function (): void {
    $rewriter = new DeployComposeRewriter('/srv/app', []);

    // relative entry passes through keeping its shape
    $yamlRel = "services:\n  web:\n    image: nginx\n    env_file:\n      - path: .env\n        required: true\n";
    $resultRelV = $rewriter->rewriteForVerification($yamlRel, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsedRelV = Yaml::parse($resultRelV);
    expect($parsedRelV['services']['web']['env_file'])->toBe([['path' => '.env', 'required' => true]]);

    $resultRelD = $rewriter->rewrite($yamlRel, '/path/docker-compose.yml', []);
    $parsedRelD = Yaml::parse($resultRelD);
    expect($parsedRelD['services']['web']['env_file'])->toBe([['path' => '.env', 'required' => true]]);

    // staged-basename match rewrites only the path key keeping the object shape
    $yamlAbs = "services:\n  web:\n    image: nginx\n    env_file:\n      - path: /data/coolify/source/.env\n        required: false\n";
    $resultAbsV = $rewriter->rewriteForVerification($yamlAbs, '/path/docker-compose.yml', [
        'bind_map' => [],
        'staged_basenames' => ['.env'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsedAbsV = Yaml::parse($resultAbsV);
    expect($parsedAbsV['services']['web']['env_file'])->toBe([['path' => './.env', 'required' => false]]);

    $resultAbsD = $rewriter->rewrite($yamlAbs, '/path/docker-compose.yml', ['.env']);
    $parsedAbsD = Yaml::parse($resultAbsD);
    expect($parsedAbsD['services']['web']['env_file'])->toBe([['path' => './.env', 'required' => false]]);
});

it('re-exposes a stripped container_name as a network alias in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    container_name: my-web\n  db:\n    image: postgres\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['networks'])->toBe(['default' => ['aliases' => ['my-web']]])
        ->and($parsed['services']['db']['networks'])->toBe(['default']);
});
