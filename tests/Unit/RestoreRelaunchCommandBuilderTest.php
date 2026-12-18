<?php

use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Support\RestoreRelaunchCommandBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->builder = new RestoreRelaunchCommandBuilder;
});

test('build: returns docker run command with -e flags from runtime_env', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1', 'ENV2=value with spaces'],
    ]);

    $command = $this->builder->build('/restored/tree', $application, [], ['/data/config', '/data/logs']);

    expect($command)->toContain('docker run -d --name my-app-restored')
        ->and($command)->toContain("-e 'ENV1=value1'")
        ->and($command)->toContain("-e 'ENV2=value with spaces'")
        ->and($command)->toContain("'nginx:latest'");
});

test('build: returns docker run command with -v flags prefixing host_path with target_path exactly once', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $storageItem1 = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $storageItem2 = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/logs',
        'mount_path' => '/var/log/nginx',
    ]);

    $command = $this->builder->build('/restored/tree', $application, [$storageItem1, $storageItem2], ['/data/config', '/data/logs']);

    expect($command)->toContain("-v '/restored/tree/data/config':'/etc/nginx'")
        ->and($command)->toContain("-v '/restored/tree/data/logs':'/var/log/nginx'")
        ->and($command)->toContain("'nginx:latest'");
});

test('build: skips storage items with null host_path', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $storageItemWithHostPath = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $storageItemWithoutHostPath = new StorageItem([
        'application_id' => 1,
        'host_path' => null,
        'mount_path' => '/tmp/cache',
    ]);

    $command = $this->builder->build('/restored/tree', $application, [$storageItemWithHostPath, $storageItemWithoutHostPath], ['/data/config']);

    expect($command)->toContain("-v '/restored/tree/data/config':'/etc/nginx'")
        ->and($command)->not->toContain('/tmp/cache')
        ->and($command)->toContain("'nginx:latest'");
});

test('build: image name is the last token', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $storageItem = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $command = $this->builder->build('/restored/tree', $application, [$storageItem], ['/data/config']);

    // The image should be the last thing in the command
    expect($command)->toEndWith("'nginx:latest'");
});

test('build: values are shell-quoted', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => ["ENV=val'ue", 'ENV2=value with "quotes"'],
    ]);

    $storageItem = new StorageItem([
        'application_id' => 1,
        'host_path' => "/data/path'with'quotes",
        'mount_path' => '/mnt/target',
    ]);

    $command = $this->builder->build('/restored/tree', $application, [$storageItem], ["/data/path'with'quotes"]);

    // Single quotes inside values should be escaped as '\''
    expect($command)->toContain("-e 'ENV=val'\\''ue'")
        ->and($command)->toContain('-e \'ENV2=value with "quotes"\'')
        ->and($command)->toContain("-v '/restored/tree/data/path'\\''with'\\''quotes':'/mnt/target'")
        ->and($command)->toContain("'nginx:latest'");
});

test('build: handles empty runtime_env gracefully', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $command = $this->builder->build('/restored/tree', $application, [], []);

    expect($command)->toBe("docker run -d --name my-app-restored 'nginx:latest'");
});

test('build: handles null runtime_env gracefully', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => null,
    ]);

    $command = $this->builder->build('/restored/tree', $application, [], []);

    expect($command)->toBe("docker run -d --name my-app-restored 'nginx:latest'");
});

test('build: emits no -v flag for storage items whose host_path is not in restoredPaths', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $includedItem = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $excludedItem = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/cache',
        'mount_path' => '/var/cache/nginx',
    ]);

    // Only /data/config is in the restored paths (simulating included=true in plan)
    $command = $this->builder->build('/restored/tree', $application, [$includedItem, $excludedItem], ['/data/config']);

    // The included item should have its mount
    expect($command)->toContain("-v '/restored/tree/data/config':'/etc/nginx'")
        // The excluded item should NOT have its mount
        ->and($command)->not->toContain('/var/cache/nginx')
        ->and($command)->not->toContain('/data/cache')
        ->and($command)->toContain("'nginx:latest'");
});

test('pathIsRestored boundary helper and mount filter with restored roots boundary', function (): void {
    $restoredRoots = ['/data/app'];

    expect(RestoreRelaunchCommandBuilder::pathIsRestored('/data/app/uploads', $restoredRoots))->toBeTrue()
        ->and(RestoreRelaunchCommandBuilder::pathIsRestored('/data/app2', $restoredRoots))->toBeFalse()
        ->and(RestoreRelaunchCommandBuilder::pathIsRestored('/data/app', $restoredRoots))->toBeTrue();

    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $storageItemUploads = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/app/uploads',
        'mount_path' => '/var/www/uploads',
    ]);

    $storageItemApp2 = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/app2',
        'mount_path' => '/var/www/app2',
    ]);

    $storageItemExact = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/app',
        'mount_path' => '/var/www/app',
    ]);

    $command = $this->builder->build('/target', $application, [$storageItemUploads, $storageItemApp2, $storageItemExact], $restoredRoots);

    expect($command)->toContain("-v '/target/data/app/uploads':'/var/www/uploads'")
        ->and($command)->not->toContain('/data/app2')
        ->and($command)->toContain("-v '/target/data/app':'/var/www/app'");
    // Mounted once with no doubled target prefix
    expect(substr_count($command, '/target/target/'))->toBe(0);
});

test('builds a stack compose command with files and env file', function (): void {
    expect($this->builder->buildStackCommand('abc123def456', ['docker-compose.yml'], true))
        ->toBe("docker compose -p abc123def456-restored -f 'docker-compose.yml' --env-file '.env' up -d");
});

test('builds a stack compose command without env file and preserves file order', function (): void {
    expect($this->builder->buildStackCommand('p', ['docker-compose.yml', 'docker-compose.override.yml'], false))
        ->toBe("docker compose -p p-restored -f 'docker-compose.yml' -f 'docker-compose.override.yml' up -d");
});

test('stack command with no files keeps only the env file flag', function (): void {
    expect($this->builder->buildStackCommand('p', [], true))
        ->toBe("docker compose -p p-restored --env-file '.env' up -d");
});

test('build: empty restoredPaths produces no -v flags at all', function (): void {
    $application = new Application([
        'slug' => 'my-app',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $storageItem = new StorageItem([
        'application_id' => 1,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $command = $this->builder->build('/restored/tree', $application, [$storageItem], []);

    expect($command)->not->toContain('-v')
        ->and($command)->toBe("docker run -d --name my-app-restored 'nginx:latest'");
});

describe('build with backup image reference', function () {
    beforeEach(function () {
        $this->server = Server::factory()->create();
        $this->application = Application::factory()->create([
            'server_id' => $this->server->id,
            'slug' => 'my-app',
            'image' => 'nginx:latest',
            'image_digest' => 'nginx@sha256:app-digest',
            'runtime_env' => [],
        ]);
    });

    it('uses backup manifest digest when present', function () {
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'manifest' => [
                'images' => [
                    [
                        'application_id' => $this->application->id,
                        'container_name' => 'my-app',
                        'compose_project' => null,
                        'compose_working_dir' => null,
                        'compose_service' => null,
                        'image' => 'nginx:latest',
                        'image_digest' => 'nginx@sha256:manifest-digest',
                    ],
                ],
            ],
        ]);

        $command = $this->builder->build('/restored/tree', $this->application, [], [], $backup);

        expect($command)->toContain("'nginx@sha256:manifest-digest'");
    });

    it('uses Application image when no backup is passed', function () {
        $command = $this->builder->build('/restored/tree', $this->application, [], []);

        expect($command)->toContain("'nginx:latest'");
    });

    it('falls back to Application image_digest when backup has no matching entry', function () {
        // Backup with a different application's image
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'manifest' => [
                'images' => [
                    [
                        'application_id' => 999, // Different app id
                        'container_name' => 'other-app',
                        'compose_project' => null,
                        'compose_working_dir' => null,
                        'compose_service' => null,
                        'image' => 'redis:latest',
                        'image_digest' => 'redis@sha256:other-digest',
                    ],
                ],
            ],
        ]);

        $command = $this->builder->build('/restored/tree', $this->application, [], [], $backup);

        // Should fall back to application's image_digest since no matching manifest entry
        expect($command)->toContain("'nginx@sha256:app-digest'");
    });

    it('falls back to Application image when backup has no matching entry and no Application image_digest', function () {
        $appWithoutDigest = Application::factory()->create([
            'server_id' => $this->server->id,
            'slug' => 'app-no-digest',
            'image' => 'mysql:8.0',
            'image_digest' => null,
            'runtime_env' => [],
        ]);

        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'manifest' => [
                'images' => [
                    [
                        'application_id' => 999,
                        'container_name' => 'other-app',
                        'compose_project' => null,
                        'compose_working_dir' => null,
                        'compose_service' => null,
                        'image' => 'redis:latest',
                        'image_digest' => 'redis@sha256:other-digest',
                    ],
                ],
            ],
        ]);

        $command = $this->builder->build('/restored/tree', $appWithoutDigest, [], [], $backup);

        // Should fall back to application's image since no matching manifest entry and no image_digest
        expect($command)->toContain("'mysql:8.0'");
    });

    it('falls back to Application image_digest when backup has matching entry with image but no digest', function () {
        $backup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'manifest' => [
                'images' => [
                    [
                        'application_id' => $this->application->id,
                        'container_name' => 'my-app',
                        'compose_project' => null,
                        'compose_working_dir' => null,
                        'compose_service' => null,
                        'image' => 'nginx:alpine',
                        'image_digest' => null,
                    ],
                ],
            ],
        ]);

        $command = $this->builder->build('/restored/tree', $this->application, [], [], $backup);

        // Application.image_digest takes precedence over manifest image when no manifest digest
        expect($command)->toContain("'nginx@sha256:app-digest'");
    });
});
