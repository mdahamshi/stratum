<?php

use App\Services\Deploy\DeployComposeRewriter;
use Symfony\Component\Yaml\Yaml;

it('strips container_name, ports, and build in verification mode', function (): void {
    $yaml = "services:\n  web:\n    container_name: web\n    image: nginx\n    ports:\n      - '80:80'\n    build: .\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => ['web' => 'nginx:latest'],
        'mem_limit' => '512m',
        'cpus' => '0.5',
        'network' => 'verify-net',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web'])->not->toHaveKey('container_name')
        ->and($parsed['services']['web'])->not->toHaveKey('ports')
        ->and($parsed['services']['web'])->not->toHaveKey('build');
});

it('excludes a build-only service with no image in verification mode', function (): void {
    $yaml = "services:\n  web:\n    build: .\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);

    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services'] ?? [])->not->toHaveKey('web');
});

it('scrubs depends_on references to an excluded build-only service', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    depends_on:\n      - migrate\n  migrate:\n    build: .\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);

    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services'])->not->toHaveKey('migrate')
        ->and($parsed['services']['web'])->not->toHaveKey('depends_on');
});

it('preserves healthcheck and depends_on in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    depends_on:\n      - db\n    healthcheck:\n      test: ['CMD', 'true']\n    environment:\n      FOO: bar\n    env_file:\n      - .env\n    secrets:\n      - mysecret\n    configs:\n      - myconfig\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['depends_on'])->toBe(['db'])
        ->and($parsed['services']['web']['healthcheck']['test'])->toBe(['CMD', 'true'])
        ->and($parsed['services']['web']['environment'])->toBe(['FOO' => 'bar'])
        ->and($parsed['services']['web']['env_file'])->toBe(['.env'])
        ->and($parsed['services']['web']['secrets'])->toBe(['mysecret'])
        ->and($parsed['services']['web']['configs'])->toBe(['myconfig']);
});

it('rewrites bind sources in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/scratch/data']);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['volumes'][0])->toBe('/scratch/data:/app/data');
});

it('emits an internal network override', function (): void {
    $result = DeployComposeRewriter::verificationOverrideYaml([
        'network' => 'verify-net',
        'volumes' => ['db_data' => '/mnt/scratch/volumes/db_data'],
        'database_mounts' => ['db' => '/dumps:/stratum-dumps:ro'],
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['networks']['verify-net']['internal'])->toBeTrue()
        ->and($parsed['volumes']['db_data']['driver_opts'])->toBe([
            'type' => 'none',
            'o' => 'bind',
            'device' => '/mnt/scratch/volumes/db_data',
        ])
        ->and($parsed['services']['db']['volumes'][0])->toBe('/dumps:/stratum-dumps:ro');
});

it('adds mem_limit and cpus to every service in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n  db:\n    image: postgres\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '256m',
        'cpus' => '1.0',
        'network' => 'default',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['mem_limit'])->toBe('256m')
        ->and($parsed['services']['web']['cpus'])->toBe('1.0')
        ->and($parsed['services']['web']['networks'])->toBe(['default'])
        ->and($parsed['services']['db']['mem_limit'])->toBe('256m')
        ->and($parsed['services']['db']['cpus'])->toBe('1.0');
});

it('leaves deploy-mode output byte-identical', function (): void {
    $yaml = "services:\n  web:\n    volumes:\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/mnt/deploy/data/data/app']);

    $expected = "services:\n  web:\n    volumes:\n      - '/mnt/deploy/data/data/app:/app/data'\n";
    $result = $rewriter->rewrite($yaml, '/path/docker-compose.yml');

    expect($result)->toBe($expected);
});

it('strips network_mode in verification mode', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    network_mode: host\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
        'network' => 'verify-net',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web'])->not->toHaveKey('network_mode')
        ->and($parsed['services']['web']['networks'])->toBe(['verify-net']);
});

it('uses existing image for a build+image service when no override image is provided', function (): void {
    $yaml = "services:\n  web:\n    build: .\n    image: myapp:local\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['image'])->toBe('myapp:local')
        ->and($parsed['services']['web'])->not->toHaveKey('build');
});

it('accepts the simplified database_mounts shape in verification override', function (): void {
    $result = DeployComposeRewriter::verificationOverrideYaml([
        'network' => 'default',
        'database_mounts' => [
            'db' => '/dumps:/stratum-dumps:ro',
            'cache' => ['/dumps/a:/a:ro', '/dumps/b:/b:ro'],
        ],
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['db']['volumes'])->toBe(['/dumps:/stratum-dumps:ro'])
        ->and($parsed['services']['cache']['volumes'])->toBe(['/dumps/a:/a:ro', '/dumps/b:/b:ro']);
});

it('emits a run-scoped name for a volume in the verification override while keeping driver_opts', function (): void {
    $result = DeployComposeRewriter::verificationOverrideYaml([
        'network' => 'default',
        'volumes' => ['db_data' => '/mnt/scratch/volumes/db_data'],
        'volume_names' => ['db_data' => 'stratum-verify-7-42-myapp_db_data'],
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['volumes']['db_data']['name'])->toBe('stratum-verify-7-42-myapp_db_data')
        ->and($parsed['volumes']['db_data']['driver_opts'])->toBe([
            'type' => 'none',
            'o' => 'bind',
            'device' => '/mnt/scratch/volumes/db_data',
        ]);
});

it('emits a name-only volume entry for a key present only in volume_names', function (): void {
    $result = DeployComposeRewriter::verificationOverrideYaml([
        'network' => 'default',
        'volume_names' => ['empty_vol' => 'stratum-verify-7-42-myapp_empty_vol'],
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['volumes']['empty_vol'])->toBe(['name' => 'stratum-verify-7-42-myapp_empty_vol']);
});

it('drops dropped string and long-syntax bind volumes while restoring rewritten binds', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n      - type: bind\n        source: /etc/localtime\n        target: /etc/localtime\n        read_only: true\n      - ./data:/app/data\n      - postgres-data:/var/lib/postgresql/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'dropped_binds' => ['/etc/localtime'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['volumes'])->toBe([
        '/scratch/data:/app/data',
        'postgres-data:/var/lib/postgresql/data',
    ]);
});

it('drops a relative bind source normalized against the working dir', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - ./etc/localtime:/etc/localtime:ro\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'dropped_binds' => ['/srv/app/etc/localtime'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['volumes'])->toBe([
        '/scratch/data:/app/data',
    ]);
});

it('omits volumes key when every volume is a dropped bind', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'dropped_binds' => ['/etc/localtime'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web'])->not->toHaveKey('volumes');
});

it('keeps the kept entry when one volume is dropped and one is kept', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'dropped_binds' => ['/etc/localtime'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['volumes'])->toBe(['/scratch/data:/app/data']);
});

it('leaves the original volumes array unchanged when there are no dropped binds', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /srv/app/data:/app/data\n      - postgres-data:/var/lib/postgresql/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['volumes'])->toBe(['/srv/app/data:/app/data', 'postgres-data:/var/lib/postgresql/data']);
});

it('stages explicit-tag service as digest image when images map has digest reference', function (): void {
    $yaml = "services:\n  web:\n    image: nginx:latest\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => ['web' => 'nginx@sha256:abcdef1234567890abcdef1234567890abcdef12'],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['image'])->toBe('nginx@sha256:abcdef1234567890abcdef1234567890abcdef12');
});

it('leaves compose image unchanged when images map entry is not a digest reference', function (): void {
    $yaml = "services:\n  web:\n    image: nginx:latest\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => ['web' => 'nginx:1.25'],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    // Non-digest override should not replace the explicit image
    expect($parsed['services']['web']['image'])->toBe('nginx:latest');
});

it('keeps an empty-mount bind as a named-volume entry in the staged compose', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /var/lib/empty-dir:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'empty_bind_mounts' => ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    // The bind source should be replaced with the generated key
    expect($parsed['services']['web']['volumes'][0])->toBe('bind_a1b2c3d4e5:/app/data');
});

it('still drops a non-directory bind while keeping empty-mount and restored binds', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /etc/localtime:/etc/localtime:ro\n      - /var/lib/empty-dir:/app/data\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/scratch/data']);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'dropped_binds' => ['/etc/localtime'],
        'empty_bind_mounts' => ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    // Non-directory bind is dropped, empty-mount bind becomes named volume, restored bind is rewritten
    expect($parsed['services']['web']['volumes'])->toBe([
        'bind_a1b2c3d4e5:/app/data',
        '/scratch/data:/app/data',
    ]);
});

it('rewrites a restored bind while keeping empty-mount bind', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /var/lib/empty-dir:/app/data\n      - ./data:/app/data\n";
    $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/scratch/data']);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'empty_bind_mounts' => ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    // Empty-mount bind becomes named volume, restored bind is rewritten
    expect($parsed['services']['web']['volumes'])->toBe([
        'bind_a1b2c3d4e5:/app/data',
        '/scratch/data:/app/data',
    ]);
});

it('adds Stratum ownership labels to a service with no labels', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'stratum_run' => 42,
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['labels'])->toBe([
        'com.stratum.managed' => 'verification',
        'com.stratum.run' => '42',
    ]);
});

it('merges Stratum ownership labels into a map-shaped labels block', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    labels:\n      FOO: bar\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'stratum_run' => 'run-7',
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['labels'])->toBe([
        'FOO' => 'bar',
        'com.stratum.managed' => 'verification',
        'com.stratum.run' => 'run-7',
    ]);
});

it('merges Stratum ownership labels into a list-shaped labels block', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    labels:\n      - FOO=bar\n      - BAZ=qux\n";
    $rewriter = new DeployComposeRewriter('/srv/app', []);
    $result = $rewriter->rewriteForVerification($yaml, '/path/docker-compose.yml', [
        'bind_map' => [],
        'images' => [],
        'stratum_run' => 42,
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['services']['web']['labels'])->toBe([
        'FOO' => 'bar',
        'BAZ' => 'qux',
        'com.stratum.managed' => 'verification',
        'com.stratum.run' => '42',
    ]);
});

it('labels the verification network as Stratum-owned with the run id', function (): void {
    $result = DeployComposeRewriter::verificationOverrideYaml([
        'network' => 'verify-net',
        'stratum_run' => 42,
    ]);
    $parsed = Yaml::parse($result);

    expect($parsed['networks']['verify-net']['internal'])->toBeTrue()
        ->and($parsed['networks']['verify-net']['labels'])->toBe([
            'com.stratum.managed' => 'verification',
            'com.stratum.run' => '42',
        ]);
});

it('handles long-syntax bind for empty-mount and restored binds', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - type: bind\n        source: /var/lib/empty-dir\n        target: /app/data\n      - type: bind\n        source: ./data\n        target: /app/config\n";
    $rewriter = new DeployComposeRewriter('/srv/app', ['/srv/app/data' => '/scratch/data']);
    $result = $rewriter->rewriteForVerification($yaml, '/path/to/docker-compose.yml', [
        'bind_map' => ['/srv/app/data' => '/scratch/data'],
        'empty_bind_mounts' => ['/var/lib/empty-dir' => 'bind_a1b2c3d4e5'],
        'images' => [],
        'mem_limit' => '512m',
        'cpus' => '0.5',
    ]);
    $parsed = Yaml::parse($result);

    // Empty-mount bind source replaced with key as a named volume, restored bind source rewritten
    expect($parsed['services']['web']['volumes'][0]['source'])->toBe('bind_a1b2c3d4e5')
        ->and($parsed['services']['web']['volumes'][0]['type'])->toBe('volume')
        ->and($parsed['services']['web']['volumes'][0])->not->toHaveKey('bind')
        ->and($parsed['services']['web']['volumes'][0]['target'])->toBe('/app/data');
    expect($parsed['services']['web']['volumes'][1]['source'])->toBe('/scratch/data')
        ->and($parsed['services']['web']['volumes'][1]['target'])->toBe('/app/config');
});

describe('DeployComposeRewriter::containerNames', function (): void {
    it('returns deduped container_name entries for a compose document declaring them', function (): void {
        $yaml = "services:\n  web:\n    image: nginx\n    container_name: my-web\n  db:\n    image: postgres\n    container_name: my-db\n  cache:\n    image: redis\n    container_name: my-web\n";
        $names = DeployComposeRewriter::containerNames($yaml);

        expect($names)->toBe(['my-web', 'my-db']);
    });

    it('returns empty array for empty or unparseable compose document', function (): void {
        expect(DeployComposeRewriter::containerNames(''))->toBe([]);
        expect(DeployComposeRewriter::containerNames('not: yaml: valid: ['))->toBe([]);
        expect(DeployComposeRewriter::containerNames("services:\n  web:\n    image: nginx\n"))->toBe([]);
    });
});
