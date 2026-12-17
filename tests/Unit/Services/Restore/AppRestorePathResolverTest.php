<?php

use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Restore\AppRestorePathResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it("derives the app's backed-up volume host paths and drops volumes absent from the snapshot", function (): void {
    $server = Server::factory()->create();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => '/srv/myapp',
    ]);

    $otherApp = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'other',
        'compose_working_dir' => '/srv/other',
    ]);

    // Included: host_path matches a snapshot path (exact after rtrim normalization)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data/app',
        'host_path' => '/var/lib/docker/volumes/appdata/_data',
    ]);

    // Dropped: host_path not in snapshot (excluded/regeneratable/plan_skip case represented by absence)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data/cache',
        'host_path' => '/var/lib/docker/volumes/cache/_data',
    ]);

    // Dropped: belongs to a different app
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $otherApp->id,
        'mount_path' => '/data/other',
        'host_path' => '/var/lib/docker/volumes/other/_data',
    ]);

    // Dropped: null host_path
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data/null',
        'host_path' => null,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => [
                '/var/lib/docker/volumes/appdata/_data/',
                '/var/lib/docker/volumes/other/_data',
            ],
        ],
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$app]))->toBe([
        '/var/lib/docker/volumes/appdata/_data',
    ]);
});

it("derives compose file paths for the app's project and working_dir and skips failed-status entries", function (): void {
    $server = Server::factory()->create();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => '/srv/myapp',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => [],
            'compose_files' => [
                [
                    'project' => 'myapp',
                    'working_dir' => '/srv/myapp',
                    'files' => ['/srv/myapp/docker-compose.yml', '/srv/myapp/.env'],
                    'status' => 'ok',
                ],
                // failed status - must be skipped
                [
                    'project' => 'myapp',
                    'working_dir' => '/srv/myapp',
                    'files' => ['/srv/myapp/should-not-appear.yml'],
                    'status' => 'failed',
                ],
                // different project
                [
                    'project' => 'other',
                    'working_dir' => '/srv/myapp',
                    'files' => ['/srv/other/docker-compose.yml'],
                    'status' => 'ok',
                ],
                // different working_dir
                [
                    'project' => 'myapp',
                    'working_dir' => '/srv/elsewhere',
                    'files' => ['/srv/elsewhere/docker-compose.yml'],
                    'status' => 'ok',
                ],
                // null/empty working_dir normalization: both null and '' are equal
                [
                    'project' => 'myapp',
                    'working_dir' => null,
                    'files' => ['/srv/myapp/null-wd.yml'],
                    'status' => 'ok',
                ],
            ],
        ],
    ]);

    // App with null working_dir should match entry with ''/null working_dir (null-''-equal)
    $nullWdApp = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => null,
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$app]))->toBe([
        '/srv/myapp/.env',
        '/srv/myapp/docker-compose.yml',
    ]);

    expect($resolver->resolve($backup, [$nullWdApp]))->toBe([
        '/srv/myapp/null-wd.yml',
    ]);
});

it("derives ok-status dump paths for the app's compose_project and skips other projects' dumps", function (): void {
    $server = Server::factory()->create();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => '/srv/myapp',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => [],
            'db_dumps' => [
                [
                    'compose_project' => 'myapp',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/2/dumps/myapp/db.sql.gz',
                ],
                // different project
                [
                    'compose_project' => 'other',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/2/dumps/other/db.sql.gz',
                ],
                // not ok status
                [
                    'compose_project' => 'myapp',
                    'status' => 'failed',
                    'dump_path' => '/var/tmp/stratum/1/2/dumps/myapp/failed.sql.gz',
                ],
                // missing status
                [
                    'compose_project' => 'myapp',
                    'dump_path' => '/var/tmp/stratum/1/2/dumps/myapp/missing-status.sql.gz',
                ],
                // empty dump_path
                [
                    'compose_project' => 'myapp',
                    'status' => 'ok',
                    'dump_path' => '',
                ],
                // non-string dump_path
                [
                    'compose_project' => 'myapp',
                    'status' => 'ok',
                    'dump_path' => null,
                ],
            ],
        ],
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$app]))->toBe([
        '/var/tmp/stratum/1/2/dumps/myapp/db.sql.gz',
    ]);
});

it('deduplicates and returns the derived paths sorted ascending', function (): void {
    $server = Server::factory()->create();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => '/srv/myapp',
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data/b',
        'host_path' => '/b/volume',
    ]);
    // duplicate volume host_path (another storage item pointing to same host path)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'mount_path' => '/data/b2',
        'host_path' => '/b/volume',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => ['/b/volume', '/a/volume'],
            'compose_files' => [
                [
                    'project' => 'myapp',
                    'working_dir' => '/srv/myapp',
                    'files' => ['/c/compose.yml', '/a/compose.yml', '/c/compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'myapp',
                    'status' => 'ok',
                    'dump_path' => '/a/dump.sql.gz',
                ],
                [
                    'compose_project' => 'myapp',
                    'status' => 'ok',
                    'dump_path' => '/c/compose.yml',
                ],
            ],
        ],
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$app]))->toBe([
        '/a/compose.yml',
        '/a/dump.sql.gz',
        '/b/volume',
        '/c/compose.yml',
    ]);
});

it('returns an empty list when the app has no data in the backup', function (): void {
    $server = Server::factory()->create();

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'myapp',
        'compose_working_dir' => '/srv/myapp',
    ]);

    // Volume exists but not in snapshot
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $app->id,
        'host_path' => '/var/lib/docker/volumes/appdata/_data',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => ['/some/other/path'],
            'compose_files' => [
                [
                    'project' => 'other',
                    'working_dir' => '/srv/other',
                    'files' => ['/srv/other/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'other',
                    'status' => 'ok',
                    'dump_path' => '/dumps/other.sql.gz',
                ],
            ],
        ],
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$app]))->toBe([]);
});

it('unions volume paths across sibling applications of one stack', function (): void {
    $server = Server::factory()->create();

    $appA = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'immich',
        'compose_working_dir' => '/srv/immich',
    ]);

    $appB = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'immich',
        'compose_working_dir' => '/srv/immich',
    ]);

    $otherProjectApp = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'other',
        'compose_working_dir' => '/srv/other',
    ]);

    // Present in snapshot (union should include)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $appA->id,
        'mount_path' => '/data/a',
        'host_path' => '/volumes/immich-server/_data',
    ]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $appB->id,
        'mount_path' => '/data/b',
        'host_path' => '/volumes/immich-db/_data',
    ]);

    // Sibling volume absent from snapshot (must be dropped)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $appB->id,
        'mount_path' => '/data/cache',
        'host_path' => '/volumes/immich-cache/_data',
    ]);

    // Different project app's volume (must not leak in)
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $otherProjectApp->id,
        'mount_path' => '/data/other',
        'host_path' => '/volumes/other/_data',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'snapshot_paths' => [
                '/volumes/immich-db/_data/',
                '/volumes/immich-server/_data',
                '/volumes/other/_data',
            ],
            'compose_files' => [
                [
                    'project' => 'immich',
                    'working_dir' => '/srv/immich',
                    'files' => ['/srv/immich/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'immich',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/2/dumps/immich/db.sql.gz',
                ],
            ],
        ],
    ]);

    $resolver = new AppRestorePathResolver;

    expect($resolver->resolve($backup, [$appA, $appB]))->toBe([
        '/srv/immich/docker-compose.yml',
        '/var/tmp/stratum/1/2/dumps/immich/db.sql.gz',
        '/volumes/immich-db/_data',
        '/volumes/immich-server/_data',
    ]);
});

it('throws InvalidArgumentException when the applications iterable is empty', function (): void {
    $server = Server::factory()->create();

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => ['snapshot_paths' => []],
    ]);

    $resolver = new AppRestorePathResolver;

    expect(fn (): array => $resolver->resolve($backup, []))
        ->toThrow(InvalidArgumentException::class);
});
