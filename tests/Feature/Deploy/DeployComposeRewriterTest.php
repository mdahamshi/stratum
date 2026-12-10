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

it('clamps a service deploy cpus limit to the scratch cap and omits the top-level key', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          cpus: '4'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('1')
        ->and($parsed['services']['mealie'])->not->toHaveKey('cpus');
});

it('clamps a service deploy memory limit to the scratch cap and omits mem_limit', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          memory: '2g'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '1g',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['memory'])->toBe('1073741824')
        ->and((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('0.5')
        ->and($parsed['services']['mealie'])->not->toHaveKey('mem_limit')
        ->and($parsed['services']['mealie'])->not->toHaveKey('cpus');
});

it('keeps a service own smaller deploy limits under min semantics', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          cpus: '0.5'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('0.5');
});

it('writes top-level caps when a service declares no limits', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['mealie']['mem_limit'])->toBe('512m')
        ->and($parsed['services']['mealie']['cpus'])->toBe('0.5');
});

it('clamps a top-level-only cpus declaration in place', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    cpus: '4'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['cpus'])->toBe('1')
        ->and($parsed['services']['mealie'])->not->toHaveKey('deploy');
});

it('caps the undeclared memory resource inside the deploy block when only deploy cpus is declared', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          cpus: '4'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('1')
        ->and((string) $parsed['services']['mealie']['deploy']['resources']['limits']['memory'])->toBe('536870912')
        ->and($parsed['services']['mealie'])->not->toHaveKey('mem_limit');
});

it('caps the undeclared cpus resource inside the deploy block when only deploy memory is declared', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          memory: '1000M'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '1048576000',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['memory'])->toBe('1048576000')
        ->and((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('1.0')
        ->and($parsed['services']['mealie'])->not->toHaveKey('cpus')
        ->and($parsed['services']['mealie'])->not->toHaveKey('mem_limit');
});

it('caps the undeclared cpus resource top-level when only top-level mem_limit is declared', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    mem_limit: '2g'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '1g',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['mem_limit'])->toBe('1073741824')
        ->and($parsed['services']['mealie']['cpus'])->toBe('0.5');
});

it('emits exactly one cpus form when both top-level and deploy cpus are declared', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    cpus: '4'\n    deploy:\n      resources:\n        limits:\n          cpus: '4'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('1')
        ->and($parsed['services']['mealie'])->not->toHaveKey('cpus');
});

it('keeps an unparseable deploy memory limit unchanged', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          memory: 'unlimited'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '1g',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['memory'])->toBe('unlimited');
});

it('keeps an unparseable deploy cpus limit unchanged', function (): void {
    $yaml = "services:\n  mealie:\n    image: nginx\n    deploy:\n      resources:\n        limits:\n          cpus: 'unlimited'\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '1.0',
    ]);
    $parsed = Yaml::parse($result);

    expect((string) $parsed['services']['mealie']['deploy']['resources']['limits']['cpus'])->toBe('unlimited')
        ->and($parsed['services']['mealie'])->not->toHaveKey('cpus');
});
